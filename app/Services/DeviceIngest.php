<?php

namespace App\Services;

use App\Events\DeviceUpdated;
use App\Models\Device;
use App\Models\DeviceChannel;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

// Stores what a device reports over MQTT (see mqtt:listen) and tells open
// dashboards about it. The device only sends raw values per channel; the
// condition (NORMAL / ALARM / SENSOR_FAULT) is decided here from each
// sensor's own limits and the device's timers.
class DeviceIngest
{
    // Every reading updates the live view; only one per interval is kept as history.
    public const HISTORY_INTERVAL_SECONDS = 30;

    // An analog input with nothing on it (no sensor, no divider) floats: the
    // ADC reads random volts that are sometimes inside the sensor's range and
    // sometimes not, so the board sends a plausible value, then null, then a
    // value again. A real 0.5-4.5 V transducer never drops out like that, so
    // an analog value only counts once the sensor has read without a gap for
    // this long; until then it is unreadable ("tidak stabil").
    public const UNSTABLE_SECONDS = 30;

    /**
     * Reading from firmware 1.x: {"temperature_in":..,"temperature_out":..},
     * the sensors "in" and "out". null means the sensor could not be read.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function readingRules(): array
    {
        return [
            'temperature_in' => ['present', 'nullable', 'numeric', 'between:-55,125'],
            'temperature_out' => ['present', 'nullable', 'numeric', 'between:-55,125'],
        ];
    }

    /**
     * Reading from firmware 2.x: {"r":[{"k":"in","v":24.5},{"k":"p1","v":null}]}.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function channelReadingRules(): array
    {
        return [
            'r' => ['present', 'array', 'max:8'],
            'r.*.k' => ['required', 'string', 'max:12'],
            'r.*.v' => ['present', 'nullable', 'numeric', 'between:-100000,100000'],
        ];
    }

    /**
     * Turns a reading message into values per channel key, or an error text.
     * Configured channels missing from the message count as unreadable;
     * keys the device has no channel for are ignored.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, ?float>|string
     */
    public static function parse(Device $device, array $data): array|string
    {
        if (array_key_exists('r', $data)) {
            $validator = Validator::make($data, self::channelReadingRules());
            if ($validator->fails()) {
                return $validator->errors()->first();
            }
            $values = collect($validator->validated()['r'])
                ->mapWithKeys(fn ($r) => [$r['k'] => $r['v'] === null ? null : (float) $r['v']])
                ->all();
        } else {
            $validator = Validator::make($data, self::readingRules());
            if ($validator->fails()) {
                return $validator->errors()->first();
            }
            $valid = $validator->validated();
            $values = [
                'in' => $valid['temperature_in'] === null ? null : (float) $valid['temperature_in'],
                'out' => $valid['temperature_out'] === null ? null : (float) $valid['temperature_out'],
            ];
        }

        if ($device->channels->isEmpty()) {
            return $values;
        }

        return $device->channels->mapWithKeys(fn (DeviceChannel $c) => [$c->key => $values[$c->key] ?? null])->all();
    }

    /** @param array<string, mixed> $data a reading message, see parse() */
    public function recordReading(Device $device, array $data): void
    {
        $values = self::parse($device, $data);
        if (is_string($values)) {
            throw new InvalidArgumentException($values);
        }
        $values = array_map(fn ($v) => $v === null ? null : round($v, 2), $values);

        $now = now();
        $unstable = $this->trackStability($device, $values, $now);
        foreach ($unstable as $key) {
            $values[$key] = null;
        }
        $previousState = $device->live_state;
        [$state, $reason] = $this->evaluate($device, $values, $now, $unstable);
        $stateChanged = $state !== $previousState;

        $keepInHistory = $stateChanged
            || ! $device->readings()
                ->where('recorded_at', '>', $now->copy()->subSeconds(self::HISTORY_INTERVAL_SECONDS))
                ->exists();

        $wasOnline = $device->isOnline();
        if (! $wasOnline) {
            $this->noteBackOnline($device, $now);
        }
        RegistrationProbation::noteReading($device, $values);
        $rssi = $data['rssi'] ?? null;
        $device->forceFill([
            'live_state' => $state,
            'live_at' => $now,
            'last_seen_at' => $now,
            'connection_status' => 'online',
        ] + (is_int($rssi) && $rssi >= -120 && $rssi <= 0 ? ['wifi_rssi' => $rssi] : []))->save();

        foreach ($device->channels as $channel) {
            // valid_since / invalid_at were filled by trackStability().
            $channel->forceFill(['live_value' => $values[$channel->key] ?? null, 'live_at' => $now])->save();
        }

        if ($keepInHistory) {
            $device->readings()->create([
                'state' => $state, 'values' => $values, 'recorded_at' => $now,
            ]);
        }

        // A new condition is an event; the very first NORMAL after start-up is not.
        if ($stateChanged && ! ($previousState === null && $state === 'NORMAL')) {
            $device->events()->create([
                'event_type' => $state, 'state' => $state, 'details' => $reason,
                'values' => $values, 'received_at' => $now,
            ]);
        }

        // A state or online change also changes colours, so ask for a full refresh.
        if (! $wasOnline || $stateChanged) {
            DeviceUpdated::notify($device, $stateChanged ? 'event' : 'status');

            return;
        }

        $live = [
            'state' => $state,
            // UTC; the browser shows it in the viewer's timezone.
            'at' => $now->copy()->utc()->toIso8601ZuluString(),
        ];
        foreach ($values as $key => $value) {
            $live["ch_{$key}"] = $value;
        }
        DeviceUpdated::notify($device, 'reading', $live);
    }

    /**
     * Remembers per channel since when it reads without a gap (valid_since)
     * and when it last could not be read (invalid_at); fills the channels of
     * $device, saved by the caller. Returns the keys of analog channels whose
     * value is not trusted yet: unreadable within UNSTABLE_SECONDS.
     *
     * @param  array<string, ?float>  $values
     * @return list<string>
     */
    private function trackStability(Device $device, array $values, $now): array
    {
        $unstable = [];
        foreach ($device->channels as $c) {
            if (($values[$c->key] ?? null) === null) {
                $c->forceFill(['invalid_at' => $now, 'valid_since' => null]);

                continue;
            }
            if ($c->valid_since === null) {
                $c->valid_since = $now;
            }
            if ($c->type === 'analog' && $c->invalid_at !== null
                && $c->invalid_at->gt($now->copy()->subSeconds(self::UNSTABLE_SECONDS))) {
                $unstable[] = $c->key;
            }
        }

        return $unstable;
    }

    /**
     * Decides the condition from one reading using the device's own rules.
     * A condition only takes effect after it has held for its confirmation
     * time, so a single odd reading changes nothing. Updates the timers on
     * $device (saved by the caller).
     *
     * @param  array<string, ?float>  $values
     * @param  list<string>  $unstable  keys of channels unreadable because they drop out
     * @return array{0: ?string, 1: ?string} [state, reason when it changes]
     */
    private function evaluate(Device $device, array $values, $now, array $unstable = []): array
    {
        $rules = $device->rules();
        $state = $device->live_state;
        $held = fn ($since) => $since === null ? 0 : $since->diffInSeconds($now, true);

        [$fault, $abnormal] = $this->checkLimits($device, $values, $unstable);

        if ($fault !== null) {
            $device->abnormal_since = null;
            $device->normal_since = null;
            $device->fault_since ??= $now;
            if ($state !== 'SENSOR_FAULT' && $held($device->fault_since) >= $rules['confirm_seconds']) {
                return ['SENSOR_FAULT', $fault];
            }

            return [$state, null];
        }

        $device->fault_since = null;
        if ($abnormal !== null) {
            $device->normal_since = null;
            $device->abnormal_since ??= $now;
            if ($state !== 'ALARM' && $held($device->abnormal_since) >= $rules['confirm_seconds']) {
                return ['ALARM', $abnormal];
            }

            return [$state, null];
        }

        $device->abnormal_since = null;
        $device->normal_since ??= $now;
        if ($state === null) {
            return ['NORMAL', null];  // first reading after adoption: nothing to confirm
        }
        if ($state !== 'NORMAL' && $held($device->normal_since) >= $rules['clear_seconds']) {
            return ['NORMAL', 'Kembali normal'];
        }

        return [$state, null];
    }

    /**
     * Every channel between its own minimum and maximum,
     * where set; a digital input in its alarm state, where set.
     *
     * @param  array<string, ?float>  $values
     * @param  list<string>  $unstable
     * @return array{0: ?string, 1: ?string} [fault, abnormal reason]
     */
    private function checkLimits(Device $device, array $values, array $unstable = []): array
    {
        if ($device->channels->isEmpty()) {
            return ['Belum ada sensor yang diatur', null];
        }
        $unreadable = $device->channels->filter(fn (DeviceChannel $c) => ($values[$c->key] ?? null) === null);
        if ($unreadable->isNotEmpty()) {
            [$flaky, $missing] = $unreadable->partition(fn (DeviceChannel $c) => in_array($c->key, $unstable, true));
            $parts = [];
            if ($missing->isNotEmpty()) {
                $parts[] = 'Sensor '.$missing->pluck('label')->join(', ', ' dan ').' tidak terbaca';
            }
            if ($flaky->isNotEmpty()) {
                $parts[] = 'Sensor '.$flaky->pluck('label')->join(', ', ' dan ').' tidak stabil (nilai hilang-muncul, cek kabel/sensor)';
            }

            return [implode('; ', $parts), null];
        }

        $reasons = [];
        foreach ($device->channels as $c) {
            $v = $values[$c->key];
            if ($c->isDigital()) {
                $active = $v >= 0.5;
                $when = $c->settings['alarm_when'] ?? null;
                if (($when === 'on' && $active) || ($when === 'off' && ! $active)) {
                    $reasons[] = $c->label.': '.$c->formatValue($v);
                }
            } else {
                [$lo, $hi] = $c->alarmLimits();
                if ($lo !== null && $v < $lo) {
                    $reasons[] = sprintf('%s %.2f %s di bawah minimum %.2f %s', $c->label, $v, $c->unit, $lo, $c->unit);
                } elseif ($hi !== null && $v > $hi) {
                    $reasons[] = sprintf('%s %.2f %s di atas maksimum %.2f %s', $c->label, $v, $c->unit, $hi, $c->unit);
                }
            }
        }

        return [null, $reasons ? implode('; ', $reasons) : null];
    }

    // From the device's MQTT status topic: "online" on connect, "offline" from
    // its Last Will when the broker loses it.
    public function recordConnection(Device $device, bool $online): void
    {
        if ($online && ! $device->isOnline()) {
            $this->noteBackOnline($device, now());
        }
        RegistrationProbation::noteConnection($device, $online);
        if (! $online) {
            // A gap in the readings: steadiness counts again from the next value.
            $device->channels()->update(['valid_since' => null]);
        }
        $device->forceFill(array_filter([
            'connection_status' => $online ? 'online' : 'offline',
            'last_seen_at' => $online ? now() : null,
        ]))->save();
        DeviceUpdated::notify($device, 'status');
    }

    /**
     * The device was offline and is heard again: remember the outage. If the
     * listener stopped receiving when the device went quiet, the server was
     * the cause. Otherwise the cause waits for the board's report of how it
     * started (DeviceAdoption::recordInfo). Saved by the caller.
     */
    private function noteBackOnline(Device $device, $now): void
    {
        if ($device->last_seen_at === null) {
            return;
        }
        $device->forceFill([
            'outage_started_at' => $device->last_seen_at,
            'outage_ended_at' => $now,
            'outage_cause' => ListenerHealth::wasDownAt($device->last_seen_at) ? 'server' : 'pending',
        ]);
    }

    /**
     * Cause of a pending outage from the board's report: if it started
     * after the outage began it lost power or restarted (its start reason
     * says which); if it kept running, only the connection dropped.
     */
    public static function causeFromBoot(Device $device): string
    {
        if ($device->booted_at === null || $device->boot_reason === null) {
            return 'unknown';
        }
        // Uptime is whole seconds and the last reading may be up to one
        // interval old, so allow a little slack.
        if ($device->booted_at->lt($device->outage_started_at->copy()->subSeconds(10))) {
            return 'network';
        }

        return Device::BOOT_CAUSES[$device->boot_reason] ?? 'power';
    }
}
