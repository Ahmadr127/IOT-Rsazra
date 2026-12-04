<?php

namespace App\Services;

use App\Events\DeviceUpdated;
use App\Models\Device;
use App\Models\DeviceEvent;
use App\Models\DeviceReading;
use Illuminate\Validation\Rule;

// Stores what a device reports, whatever transport it arrived on (HTTP or MQTT),
// and tells open dashboards about it.
class DeviceIngest
{
    // Every reading updates the live view; only one per interval is kept as history.
    public const HISTORY_INTERVAL_SECONDS = 30;

    /** @return array<string, array<int, mixed>> */
    public static function eventRules(): array
    {
        return [
            'event_type' => ['required', 'string', Rule::in(DeviceEvent::TYPES)],
            'state' => ['required', 'string', Rule::in(DeviceEvent::STATES)],
            'temperature_in' => ['present', 'nullable', 'numeric', 'between:-55,125'],
            'temperature_out' => ['present', 'nullable', 'numeric', 'between:-55,125'],
            'delta' => ['present', 'nullable', 'numeric', 'between:-200,200'],
            'details' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * A raw reading. null means the sensor could not be read. Older firmware
     * also sends "state" and "delta"; both are ignored, the server decides.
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

    public function __construct(private Settings $settings) {}

    /** @param array<string, mixed> $data validated against eventRules() */
    public function recordEvent(Device $device, array $data): DeviceEvent
    {
        $now = now();
        $event = $device->events()->create($data + ['received_at' => $now]);
        $device->forceFill(['last_seen_at' => $now, 'connection_status' => 'online'])->save();
        DeviceUpdated::notify($device, 'event');

        return $event;
    }

    /** @param array<string, mixed> $data validated against readingRules() */
    public function recordReading(Device $device, array $data): void
    {
        $now = now();
        $in = $data['temperature_in'] === null ? null : round((float) $data['temperature_in'], 2);
        $out = $data['temperature_out'] === null ? null : round((float) $data['temperature_out'], 2);
        $delta = $in !== null && $out !== null ? round($in - $out, 2) : null;

        $previousState = $device->live_state;
        [$state, $reason] = $this->evaluate($device, $in, $out, $delta, $now);
        $stateChanged = $state !== $previousState;

        $keepInHistory = $stateChanged
            || ! $device->readings()
                ->where('recorded_at', '>', $now->copy()->subSeconds(self::HISTORY_INTERVAL_SECONDS))
                ->exists();

        $wasOnline = $device->isOnline();
        $device->forceFill([
            'live_state' => $state,
            'live_temperature_in' => $in,
            'live_temperature_out' => $out,
            'live_delta' => $delta,
            'live_at' => $now,
            'last_seen_at' => $now,
            'connection_status' => 'online',
        ])->save();

        if ($keepInHistory) {
            $device->readings()->create([
                'state' => $state, 'temperature_in' => $in, 'temperature_out' => $out, 'delta' => $delta, 'recorded_at' => $now,
            ]);
        }

        // A new condition is an event; the very first NORMAL after start-up is not.
        if ($stateChanged && ! ($previousState === null && $state === 'NORMAL')) {
            $device->events()->create([
                'event_type' => $state, 'state' => $state, 'details' => $reason,
                'temperature_in' => $in, 'temperature_out' => $out, 'delta' => $delta, 'received_at' => $now,
            ]);
        }

        // A state or online change also changes colours, so ask for a full refresh.
        if (! $wasOnline || $stateChanged) {
            DeviceUpdated::notify($device, $stateChanged ? 'event' : 'status');

            return;
        }

        DeviceUpdated::notify($device, 'reading', [
            'state' => $state,
            'temperature_in' => $in,
            'temperature_out' => $out,
            'delta' => $delta,
            'time' => $now->inDisplayTz()->format('H:i:s'),
            'at' => $now->inDisplayTz()->format('d/m/Y H:i:s'),
        ]);
    }

    /**
     * Decides the condition from one reading using the Settings page rules.
     * A condition only takes effect after it has held for its confirmation
     * time, so a single odd reading changes nothing. Updates the timers on
     * $device (saved by the caller).
     *
     * @return array{0: ?string, 1: ?string} [state, reason when it changes]
     */
    private function evaluate(Device $device, ?float $in, ?float $out, ?float $delta, $now): array
    {
        $rules = $this->settings->all();
        $state = $device->live_state;
        $held = fn ($since) => $since === null ? 0 : $since->diffInSeconds($now, true);

        if ($in === null || $out === null) {
            $device->abnormal_since = null;
            $device->normal_since = null;
            $device->fault_since ??= $now;
            if ($state !== 'SENSOR_FAULT' && $held($device->fault_since) >= $rules['confirm_seconds']) {
                $which = $in === null && $out === null ? 'INLET dan OUTLET' : ($in === null ? 'INLET' : 'OUTLET');

                return ['SENSOR_FAULT', "Sensor {$which} tidak terbaca"];
            }

            return [$state, null];
        }

        $device->fault_since = null;
        $tooHot = $in > $rules['temp_high'];
        $notCooling = $delta < $rules['delta_min'];

        if ($tooHot || $notCooling) {
            $device->normal_since = null;
            $device->abnormal_since ??= $now;
            if ($state !== 'ALARM' && $held($device->abnormal_since) >= $rules['confirm_seconds']) {
                return ['ALARM', $tooHot
                    ? sprintf('Suhu inlet %.1f °C di atas batas %.1f °C', $in, $rules['temp_high'])
                    : sprintf('ΔT %.1f °C di bawah minimum %.1f °C (AC tidak mendinginkan)', $delta, $rules['delta_min'])];
            }

            return [$state, null];
        }

        $device->abnormal_since = null;
        $device->normal_since ??= $now;
        if ($state === null) {
            return ['NORMAL', null];  // first reading after registration: nothing to confirm
        }
        if ($state !== 'NORMAL' && $held($device->normal_since) >= $rules['clear_seconds']) {
            return ['NORMAL', 'Kembali normal'];
        }

        return [$state, null];
    }

    public function recordHeartbeat(Device $device): void
    {
        $device->forceFill(['last_seen_at' => now(), 'connection_status' => 'online'])->save();
        DeviceUpdated::notify($device, 'heartbeat');
    }

    // From the device's MQTT status topic: "online" on connect, "offline" from
    // its Last Will when the broker loses it.
    public function recordConnection(Device $device, bool $online): void
    {
        $device->forceFill(array_filter([
            'connection_status' => $online ? 'online' : 'offline',
            'last_seen_at' => $online ? now() : null,
        ]))->save();
        DeviceUpdated::notify($device, 'status');
    }
}
