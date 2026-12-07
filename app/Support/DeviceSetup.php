<?php

namespace App\Support;

use App\Models\Device;
use App\Models\DeviceChannel;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// The device form shared by "Adopsi" and "Ubah": identity, profile, sensor
// channels and detection rules.
//   ac_temperature: two DS18B20 probes "in" (INLET) and "out" (OUTLET),
//                   chosen from the probes the board found on its bus.
//   pressure:       1–4 analog transducers "p1".."p4" on ADC1 pins, each
//                   with its own measuring range and alarm minimum/maximum.
class DeviceSetup
{
    public const MAX_ANALOG_CHANNELS = 4;

    public const ONEWIRE_PINS = [4, 13, 14, 16, 17, 18, 19, 21, 22, 23, 25, 26, 27, 32, 33];

    /** Values a new pressure channel starts with. */
    public const ANALOG_DEFAULTS = [
        'label' => 'Tekanan', 'pin' => 34, 'unit' => 'bar', 'min' => 0, 'max' => 10,
        'v_min' => 0.5, 'v_max' => 4.5, 'divider' => 1.5, 'rule_min' => null, 'rule_max' => null,
    ];

    /** @return array<string, mixed> validated form data */
    public static function validate(Request $request): array
    {
        $ac = $request->input('profile') === 'ac_temperature';
        $rom = ['nullable', 'string', 'regex:/\A[0-9A-Fa-f]{16}\z/'];

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_enabled' => ['nullable', 'boolean'],
            'profile' => ['required', Rule::in(array_keys(Device::PROFILES))],
            'interval_seconds' => ['required', 'integer', 'between:1,60'],
            'confirm_seconds' => ['required', 'integer', 'between:1,3600'],
            'clear_seconds' => ['required', 'integer', 'between:1,3600'],
            'online_timeout_seconds' => ['required', 'integer', 'between:30,3600'],
        ] + ($ac ? [
            'temp_high' => ['required', 'numeric', 'between:0,80'],
            'delta_min' => ['required', 'numeric', 'between:0,30'],
            'onewire_pin' => ['required', 'integer', Rule::in(self::ONEWIRE_PINS)],
            'inlet_rom' => $rom,
            'outlet_rom' => array_merge($rom, ['different:inlet_rom']),
        ] : [
            'channels' => ['required', 'array', 'min:1', 'max:'.self::MAX_ANALOG_CHANNELS],
            'channels.*.label' => ['required', 'string', 'max:60'],
            'channels.*.pin' => ['required', 'integer', 'distinct', Rule::in(DeviceChannel::ANALOG_PINS)],
            'channels.*.unit' => ['required', 'string', 'max:12'],
            'channels.*.min' => ['required', 'numeric'],
            'channels.*.max' => ['required', 'numeric', 'different:channels.*.min'],
            'channels.*.v_min' => ['required', 'numeric', 'between:0,5'],
            'channels.*.v_max' => ['required', 'numeric', 'between:0,5', 'gt:channels.*.v_min'],
            'channels.*.divider' => ['required', 'numeric', 'between:1,10'],
            'channels.*.rule_min' => ['nullable', 'numeric'],
            'channels.*.rule_max' => ['nullable', 'numeric'],
        ]), [
            'outlet_rom.different' => 'Probe OUTLET harus berbeda dari probe INLET.',
            'channels.*.pin.distinct' => 'Setiap sensor tekanan harus memakai pin yang berbeda.',
            'channels.*.v_max.gt' => 'Tegangan maksimum harus lebih besar dari tegangan minimum.',
        ]);

        // Both alarm limits are optional, so compare them only when both are set.
        foreach ($data['channels'] ?? [] as $i => $c) {
            if (isset($c['rule_min'], $c['rule_max']) && $c['rule_min'] >= $c['rule_max']) {
                throw ValidationException::withMessages([
                    "channels.{$i}.rule_max" => 'Batas maksimum harus lebih besar dari batas minimum.',
                ]);
            }
        }

        return $data;
    }

    /**
     * Saves the form onto the device and its channels. Returns true when the
     * sensor setup the board needs changed (a new config version is due).
     *
     * @param  array<string, mixed>  $data  from validate()
     */
    public static function apply(Device $device, array $data, bool $enabled): bool
    {
        $before = $device->exists ? [$device->profile, $device->sensorConfig()] : null;
        $profileChanged = $device->exists && $device->profile !== $data['profile'];

        $device->fill([
            'name' => $data['name'],
            'location' => $data['location'] ?? null,
            'description' => $data['description'] ?? null,
            'profile' => $data['profile'],
            'device_type' => $data['profile'],
            'reading_interval_ms' => $data['interval_seconds'] * 1000,
            'rule_confirm_seconds' => $data['confirm_seconds'],
            'rule_clear_seconds' => $data['clear_seconds'],
            'rule_online_timeout_seconds' => $data['online_timeout_seconds'],
        ]);
        $device->is_enabled = $enabled;
        if ($data['profile'] === 'ac_temperature') {
            $device->fill([
                'rule_temp_high' => $data['temp_high'],
                'rule_delta_min' => $data['delta_min'],
                'onewire_pin' => $data['onewire_pin'],
            ]);
        }
        if ($profileChanged) {
            // A different kind of measurement starts from a clean condition.
            $device->forceFill([
                'live_state' => null, 'live_temperature_in' => null, 'live_temperature_out' => null, 'live_delta' => null,
                'abnormal_since' => null, 'normal_since' => null, 'fault_since' => null,
            ]);
        }
        $device->save();

        $channels = $data['profile'] === 'ac_temperature'
            ? [
                ['key' => 'in', 'label' => 'INLET', 'type' => 'ds18b20', 'role' => 'inlet', 'unit' => '°C',
                    'settings' => ['rom' => isset($data['inlet_rom']) ? strtoupper($data['inlet_rom']) : null], 'rule_min' => null, 'rule_max' => null],
                ['key' => 'out', 'label' => 'OUTLET', 'type' => 'ds18b20', 'role' => 'outlet', 'unit' => '°C',
                    'settings' => ['rom' => isset($data['outlet_rom']) ? strtoupper($data['outlet_rom']) : null], 'rule_min' => null, 'rule_max' => null],
            ]
            : collect(array_values($data['channels']))->map(fn ($c, $i) => [
                'key' => 'p'.($i + 1), 'label' => $c['label'], 'type' => 'analog', 'role' => null, 'unit' => $c['unit'],
                'settings' => [
                    'pin' => (int) $c['pin'], 'min' => (float) $c['min'], 'max' => (float) $c['max'],
                    'v_min' => (float) $c['v_min'], 'v_max' => (float) $c['v_max'], 'divider' => (float) $c['divider'],
                ],
                'rule_min' => $c['rule_min'] ?? null, 'rule_max' => $c['rule_max'] ?? null,
            ])->all();

        $keys = array_column($channels, 'key');
        $device->channels()->whereNotIn('key', $keys)->delete();
        foreach ($channels as $position => $channel) {
            $device->channels()->updateOrCreate(['key' => $channel['key']], $channel + ['position' => $position]);
        }
        $device->load('channels');

        return $before === null || $before !== [$device->profile, $device->sensorConfig()];
    }

    /**
     * Starting values for the form.
     *
     * @return array<string, mixed>
     */
    public static function formValues(Device $device): array
    {
        $rules = $device->exists ? $device->rules() : Device::STARTING_RULES;
        $channels = $device->exists ? $device->channels : collect();
        $analog = $channels->where('type', 'analog')->values()->map(fn (DeviceChannel $c) => [
            'label' => $c->label, 'unit' => $c->unit, 'rule_min' => $c->rule_min, 'rule_max' => $c->rule_max,
        ] + $c->settings)->all();

        return [
            'profile' => $device->profile ?: 'ac_temperature',
            'interval_seconds' => intdiv($device->reading_interval_ms ?: 2000, 1000),
            'onewire_pin' => $device->onewire_pin ?: 4,
            'inlet_rom' => $channels->firstWhere('role', 'inlet')?->settings['rom'] ?? null,
            'outlet_rom' => $channels->firstWhere('role', 'outlet')?->settings['rom'] ?? null,
            'channels' => $analog ?: [self::ANALOG_DEFAULTS],
        ] + $rules;
    }
}
