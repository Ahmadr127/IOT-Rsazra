<?php

namespace App\Support;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Models\SensorType;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// The device form shared by "Adopsi" and "Ubah": identity, profile, sensor
// channels and detection rules.
//   ac_temperature: two DS18B20 probes "in" (INLET) and "out" (OUTLET),
//                   chosen from the probes the board found on its bus.
//   sensors:        1–8 sensors "s1".."s8", each of a sensor type picked from
//                   "Jenis sensor" and adjusted per device (pin or probe,
//                   calibration, alarm rule).
class DeviceSetup
{
    public const MAX_CHANNELS = 8;

    public const ONEWIRE_PINS = [4, 13, 14, 16, 17, 18, 19, 21, 22, 23, 25, 26, 27, 32, 33];

    /** Settings keys each driver keeps per channel. */
    private const DRIVER_SETTINGS = [
        'ds18b20' => ['rom'],
        'analog' => ['pin', 'min', 'max', 'v_min', 'v_max', 'divider'],
        'digital' => ['pin', 'pull', 'active_low', 'on_label', 'off_label', 'alarm_when'],
    ];

    /**
     * @param  ?string  $firmware  firmware version of the board, when known
     * @return array<string, mixed> validated form data; channels carry their "driver"
     */
    public static function validate(Request $request, ?string $firmware = null): array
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
            'channels' => ['required', 'array', 'min:1', 'max:'.self::MAX_CHANNELS],
            'channels.*.sensor_type_id' => ['required', 'integer', Rule::exists('sensor_types', 'id')],
            'channels.*.label' => ['required', 'string', 'max:60'],
        ]), [
            'outlet_rom.different' => 'Sensor OUTLET harus berbeda dari sensor INLET.',
            'channels.required' => 'Tambahkan minimal satu sensor.',
            'channels.*.sensor_type_id.required' => 'Pilih jenis sensor.',
        ]);

        if (! $ac) {
            $data = array_merge($data, self::validateChannels($request, $firmware));
        }

        return $data;
    }

    /** @return array{channels: list<array<string, mixed>>, onewire_pin?: int} */
    private static function validateChannels(Request $request, ?string $firmware): array
    {
        $input = array_values($request->input('channels', []));
        $types = SensorType::query()->whereIn('id', array_column($input, 'sensor_type_id'))->get()->keyBy('id');

        $rules = [];
        foreach ($input as $i => $c) {
            $type = $types[(int) $c['sensor_type_id']];
            $p = "channels.{$i}.";
            $rules += match ($type->driver) {
                'ds18b20' => [
                    $p.'rom' => ['nullable', 'string', 'regex:/\A[0-9A-Fa-f]{16}\z/'],
                ],
                'analog' => [
                    $p.'pin' => ['required', 'integer', Rule::in(DeviceChannel::ANALOG_PINS)],
                    $p.'min' => ['required', 'numeric'],
                    $p.'max' => ['required', 'numeric', 'different:'.$p.'min'],
                    $p.'v_min' => ['required', 'numeric', 'between:0,5'],
                    $p.'v_max' => ['required', 'numeric', 'between:0,5', 'gt:'.$p.'v_min'],
                    $p.'divider' => ['required', 'numeric', 'between:1,10'],
                ],
                'digital' => [
                    $p.'pin' => ['required', 'integer', Rule::in(DeviceChannel::DIGITAL_PINS)],
                    $p.'pull' => ['required', Rule::in(array_keys(SensorType::PULLS))],
                    $p.'active_low' => ['required', 'boolean'],
                    $p.'on_label' => ['required', 'string', 'max:30'],
                    $p.'off_label' => ['required', 'string', 'max:30'],
                    $p.'alarm_when' => ['nullable', Rule::in(array_keys(SensorType::ALARM_WHEN))],
                ],
            };
            if (! $type->isDigital()) {
                $rules += [
                    $p.'unit' => ['required', 'string', 'max:12'],
                    $p.'rule_min' => ['nullable', 'numeric'],
                    $p.'rule_max' => ['nullable', 'numeric'],
                ];
            }
        }
        // The board always drives this pin (DS18B20 bus and probe scan), so no other sensor may use it.
        $rules['onewire_pin'] = ['required', 'integer', Rule::in(self::ONEWIRE_PINS)];

        $validator = Validator::make(['channels' => $input] + $request->only('onewire_pin'), $rules, [
            'channels.*.v_max.gt' => 'Tegangan maksimum harus lebih besar dari tegangan minimum.',
        ]);
        $errors = array_map(fn (array $m) => $m[0], $validator->errors()->toArray());
        $validated = $validator->valid();
        $onewirePin = (int) ($validated['onewire_pin'] ?? 0);

        // Checks across sensors; a field that is already wrong is not checked again.
        $pins = [];
        $roms = [];
        foreach ($input as $i => $c) {
            $type = $types[(int) $c['sensor_type_id']];
            $add = function (string $field, string $message) use (&$errors, $i) {
                $errors["channels.{$i}.{$field}"] ??= $message;
            };
            if (! $type->isDigital() && is_numeric($c['rule_min'] ?? null) && is_numeric($c['rule_max'] ?? null) && (float) $c['rule_min'] >= (float) $c['rule_max']) {
                $add('rule_max', 'Batas maksimum harus lebih besar dari batas minimum.');
            }
            if (in_array($type->driver, ['analog', 'digital'], true) && is_numeric($c['pin'] ?? null)) {
                $pin = (int) $c['pin'];
                if (isset($pins[$pin])) {
                    $add('pin', "GPIO{$pin} sudah dipakai sensor lain.");
                } elseif ($pin === $onewirePin) {
                    $add('pin', "GPIO{$pin} dipakai sebagai pin data One-Wire.");
                }
                $pins[$pin] = true;
            }
            if ($type->isDigital() && ($c['pull'] ?? 'none') !== 'none' && in_array((int) ($c['pin'] ?? 0), DeviceChannel::NO_PULL_PINS, true)) {
                $add('pull', 'GPIO34–39 tidak punya pull-up/pull-down internal. Pasang resistor luar dan pilih "Tanpa".');
            }
            if ($type->driver === 'ds18b20' && is_string($c['rom'] ?? null) && $c['rom'] !== '') {
                $rom = strtoupper($c['rom']);
                if (isset($roms[$rom])) {
                    $add('rom', 'Sensor One-Wire ini sudah dipakai di baris lain.');
                }
                $roms[$rom] = true;
            }
            $needs = SensorType::DRIVER_FIRMWARE[$type->driver];
            if ($firmware !== null && preg_match('/\A\d+\.\d+\.\d+/', $firmware) && version_compare($firmware, $needs, '<')) {
                $add('sensor_type_id', "Jenis sensor ini butuh firmware {$needs} atau lebih baru (papan ini {$firmware}). Perbarui firmware papan dulu.");
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $channels = [];
        foreach ($input as $i => $c) {
            $type = $types[(int) $c['sensor_type_id']];
            $v = $validated['channels'][$i] ?? [];
            $channels[] = ['type' => $type, 'label' => (string) $c['label']] + $v;
        }

        return ['channels' => $channels, 'onewire_pin' => $onewirePin];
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
            ]);
        }
        if (isset($data['onewire_pin'])) {
            $device->onewire_pin = $data['onewire_pin'];
        }
        if ($profileChanged) {
            // A different kind of measurement starts from a clean condition.
            $device->forceFill([
                'live_state' => null, 'live_temperature_in' => null, 'live_temperature_out' => null, 'live_delta' => null,
                'abnormal_since' => null, 'normal_since' => null, 'fault_since' => null,
            ]);
        }
        $device->save();

        if ($data['profile'] === 'ac_temperature') {
            $typeId = SensorType::defaultTemperature()?->id;
            $channels = [
                ['key' => 'in', 'label' => 'INLET', 'type' => 'ds18b20', 'role' => 'inlet', 'unit' => '°C', 'sensor_type_id' => $typeId,
                    'settings' => ['rom' => isset($data['inlet_rom']) ? strtoupper($data['inlet_rom']) : null], 'rule_min' => null, 'rule_max' => null],
                ['key' => 'out', 'label' => 'OUTLET', 'type' => 'ds18b20', 'role' => 'outlet', 'unit' => '°C', 'sensor_type_id' => $typeId,
                    'settings' => ['rom' => isset($data['outlet_rom']) ? strtoupper($data['outlet_rom']) : null], 'rule_min' => null, 'rule_max' => null],
            ];
        } else {
            $channels = collect($data['channels'])->values()->map(function (array $c, int $i) {
                /** @var SensorType $type */
                $type = $c['type'];
                $settings = ['decimals' => $type->decimals];
                foreach (self::DRIVER_SETTINGS[$type->driver] as $key) {
                    $settings[$key] = $c[$key] ?? null;
                }
                $settings = match ($type->driver) {
                    'ds18b20' => ['rom' => $settings['rom'] ? strtoupper($settings['rom']) : null] + $settings,
                    'analog' => array_merge($settings, ['pin' => (int) $settings['pin']] + array_map('floatval', array_intersect_key($settings, array_flip(['min', 'max', 'v_min', 'v_max', 'divider'])))),
                    'digital' => array_merge($settings, ['pin' => (int) $settings['pin'], 'active_low' => (bool) $settings['active_low'], 'alarm_when' => $settings['alarm_when'] ?: null]),
                };

                return [
                    'key' => 's'.($i + 1), 'label' => $c['label'], 'type' => $type->driver, 'role' => null,
                    'sensor_type_id' => $type->id, 'unit' => $type->isDigital() ? '' : $c['unit'],
                    'settings' => $settings,
                    'rule_min' => $type->isDigital() ? null : ($c['rule_min'] ?? null),
                    'rule_max' => $type->isDigital() ? null : ($c['rule_max'] ?? null),
                ];
            })->all();
        }

        $keys = array_column($channels, 'key');
        $device->channels()->whereNotIn('key', $keys)->delete();
        foreach ($channels as $position => $channel) {
            $device->channels()->updateOrCreate(['key' => $channel['key']], $channel + ['position' => $position]);
        }
        $device->load('channels');

        return $before === null || $before !== [$device->profile, $device->sensorConfig()];
    }

    /** @return Collection<int, SensorType> types to pick from, by name */
    public static function types(): Collection
    {
        return SensorType::query()->orderBy('name')->get();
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
        $sensors = $device->isAcTemperature() ? [] : $channels->values()->map(fn (DeviceChannel $c) => [
            'sensor_type_id' => $c->sensor_type_id, 'label' => $c->label, 'unit' => $c->unit,
            'rule_min' => $c->rule_min, 'rule_max' => $c->rule_max,
        ] + array_diff_key($c->settings ?? [], ['decimals' => true]))->all();

        return [
            'profile' => $device->exists ? ($device->profile ?: 'ac_temperature') : 'sensors',
            'interval_seconds' => intdiv($device->reading_interval_ms ?: 2000, 1000),
            'onewire_pin' => $device->onewire_pin ?: 4,
            'inlet_rom' => $channels->firstWhere('role', 'inlet')?->settings['rom'] ?? null,
            'outlet_rom' => $channels->firstWhere('role', 'outlet')?->settings['rom'] ?? null,
            'channels' => $sensors ?: [['sensor_type_id' => null, 'label' => '']],
        ] + $rules;
    }
}
