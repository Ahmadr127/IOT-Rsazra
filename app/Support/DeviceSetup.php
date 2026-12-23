<?php

namespace App\Support;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Models\SensorType;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// The device form shared by "Daftarkan" and "Ubah": identity, sensors and
// detection timers. A device has 1–8 sensors, each of a sensor type picked
// from "Jenis sensor" and adjusted per device (pin or One-Wire sensor,
// calibration, alarm limits). A sensor keeps its channel key ("s1", or "in"
// for devices made before) for as long as it exists, so its history stays.
class DeviceSetup
{
    public const MAX_CHANNELS = 8;

    /** "Nama perangkat": the same rule on the form and on "Pasang & daftarkan". */
    public const NAME_RULES = ['required', 'string', 'max:150'];

    /** Two devices never share a name (compared trimmed, case ignored). */
    public const NAME_TAKEN_MESSAGE = 'Nama perangkat ":name" sudah dipakai perangkat lain. Pakai nama lain.';

    /** "Lokasi": required on the form and on "Pasang & daftarkan" (older devices may still have none). */
    public const LOCATION_RULES = ['required', 'string', 'max:150'];

    /** No sensor found on the board and none added by hand. */
    public const NO_SENSOR_MESSAGE = 'Tidak ada sensor. Tambahkan minimal satu sensor atau cek kabel/pin.';

    public const ONEWIRE_PINS =[4, 13, 14, 16, 17, 18, 19, 21, 22, 23, 25, 26, 27, 32, 33];

    /** Settings keys each driver keeps per channel. */
    private const DRIVER_SETTINGS = [
        'ds18b20' => ['rom'],
        'analog' => ['pin', 'min', 'max', 'v_min', 'v_max', 'divider'],
        'digital' => ['pin', 'pull', 'active_low', 'on_label', 'off_label', 'alarm_when'],
        'dht' => ['pin', 'measure'],
    ];

    /** Lowercase and trimmed: how names are compared (same as the lower(btrim(name)) index). */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /** The device that already uses this name, other than $ignore (the one being edited). */
    public static function deviceWithName(string $name, ?Device $ignore = null): ?Device
    {
        return Device::query()
            ->whereRaw('lower(btrim(name)) = ?', [self::nameKey($name)])
            ->when($ignore?->exists, fn ($q) => $q->whereKeyNot($ignore->id))
            ->first();
    }

    /** The board reported other sensors than the ones set up for this device. */
    public static function sensorsDiffer(Device $device): bool
    {
        $prefill = SensorDetection::fromHardware($device->hardware)->prefill(self::formValues($device)['channels']);

        return $prefill['dropped'] !== [] || $prefill['added'] !== [];
    }

    /**
     * NAME_RULES plus "not used by another device".
     *
     * @return list<mixed>
     */
    public static function nameRules(?Device $ignore = null): array
    {
        return [...self::NAME_RULES, function (string $attribute, mixed $value, Closure $fail) use ($ignore): void {
            if (is_string($value) && trim($value) !== '' && self::deviceWithName($value, $ignore)) {
                $fail(str_replace(':name', trim($value), self::NAME_TAKEN_MESSAGE));
            }
        }];
    }

    /**
     * Firmware driver of a sensor row: its type's, except that a One-Wire
     * temperature type (e.g. "Suhu") may be read from a DHT sensor instead
     * (row field driver = "dht"), so a DHT's temperature is a "Suhu" like
     * any other.
     *
     * @param  array<string, mixed>  $row
     */
    public static function rowDriver(SensorType $type, array $row): string
    {
        return $type->driver === 'ds18b20' && ($row['driver'] ?? null) === 'dht' ? 'dht' : $type->driver;
    }

    /**
     * @param  ?string  $firmware  firmware version of the board, when known
     * @param  ?Device  $device  the device being edited: its One-Wire pin is kept when the form has no One-Wire sensor
     * @return array<string, mixed> validated form data; channels carry their "driver"
     */
    public static function validate(Request $request, ?string $firmware = null, ?Device $device = null): array
    {
        $data = $request->validate([
            'name' => self::nameRules($device),
            'location' => self::LOCATION_RULES,
            'description' => ['nullable', 'string', 'max:2000'],
            'is_enabled' => ['nullable', 'boolean'],
            'interval_seconds' => ['required', 'integer', 'between:1,60'],
            'confirm_seconds' => ['required', 'integer', 'between:1,3600'],
            'clear_seconds' => ['required', 'integer', 'between:1,3600'],
            'online_timeout_seconds' => ['required', 'integer', 'between:30,3600'],
            // A device without any sensor is never registered (nor kept by "Ubah").
            'channels' => ['required', 'array', 'min:1', 'max:'.self::MAX_CHANNELS],
            'channels.*.sensor_type_id' => ['required', 'integer', Rule::exists('sensor_types', 'id')],
            'channels.*.label' => ['required', 'string', 'max:60'],
            'channels.*.key' => ['nullable', 'string', 'max:12'],
            'channels.*.driver' => ['nullable', Rule::in(array_keys(SensorType::DRIVERS))],
        ], [
            'channels.required' => self::NO_SENSOR_MESSAGE,
            'channels.min' => self::NO_SENSOR_MESSAGE,
            'channels.*.sensor_type_id.required' => 'Pilih jenis sensor.',
        ]);

        $data['name'] = trim($data['name']);
        $data['location'] = trim($data['location']);

        return array_merge($data, self::validateChannels($request, $firmware, $device));
    }

    /** @return array{channels: list<array<string, mixed>>, onewire_pin: int} */
    private static function validateChannels(Request $request, ?string $firmware, ?Device $device): array
    {
        $input = array_values($request->input('channels', []));
        $types = SensorType::query()->whereIn('id', array_column($input, 'sensor_type_id'))->get()->keyBy('id');

        $rules = [];
        $drivers = [];
        foreach ($input as $i => $c) {
            $type = $types[(int) $c['sensor_type_id']];
            $drivers[$i] = self::rowDriver($type, $c);
            if ($drivers[$i] === 'dht' && $type->driver !== 'dht') {
                $input[$i]['measure'] = 'temperature';  // a temperature type read from a DHT
            }
            $p = "channels.{$i}.";
            $rules += match ($drivers[$i]) {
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
                'dht' => [
                    $p.'pin' => ['required', 'integer', Rule::in(DeviceChannel::DHT_PINS)],
                    $p.'measure' => ['required', Rule::in(array_keys(SensorType::MEASURES))],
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
        // It is asked (and checked) only when a sensor is read over One-Wire; otherwise the form
        // hides it and the device keeps its pin (GPIO4 for a new one), still reserved.
        $usesOneWire = in_array('ds18b20', $drivers, true);
        if ($usesOneWire) {
            $rules['onewire_pin'] = ['required', 'integer', Rule::in(self::ONEWIRE_PINS)];
        }

        $validator = Validator::make(['channels' => $input] + $request->only('onewire_pin'), $rules, [
            'channels.*.v_max.gt' => 'Tegangan maksimum harus lebih besar dari tegangan minimum.',
        ]);
        $errors = array_map(fn (array $m) => $m[0], $validator->errors()->toArray());
        $validated = $validator->valid();
        $sent = $request->input('onewire_pin');
        $onewirePin = match (true) {
            $usesOneWire => (int) ($validated['onewire_pin'] ?? 0),
            is_numeric($sent) && in_array((int) $sent, self::ONEWIRE_PINS, true) => (int) $sent,
            default => (int) ($device?->onewire_pin ?: 4),
        };

        // Checks across sensors; a field that is already wrong is not checked again.
        $oneWireTaken = fn (int $pin) => $usesOneWire
            ? "GPIO{$pin} dipakai sebagai pin data One-Wire."
            : "GPIO{$pin} dicadangkan papan untuk sensor One-Wire. Pilih pin lain.";
        $pins = [];   // pin => 'io' (analog/digital) or 'dht'
        $dhtUsed = [];
        $roms = [];
        foreach ($input as $i => $c) {
            $type = $types[(int) $c['sensor_type_id']];
            $driver = $drivers[$i];
            $add = function (string $field, string $message) use (&$errors, $i) {
                $errors["channels.{$i}.{$field}"] ??= $message;
            };
            // Limits apply per field (an empty one follows the type), so check the pair in force.
            $ownMin = is_numeric($c['rule_min'] ?? null) ? (float) $c['rule_min'] : null;
            $ownMax = is_numeric($c['rule_max'] ?? null) ? (float) $c['rule_max'] : null;
            $lo = $ownMin ?? $type->rule_min;
            $hi = $ownMax ?? $type->rule_max;
            if (! $type->isDigital() && ($ownMin !== null || $ownMax !== null) && $lo !== null && $hi !== null && $lo >= $hi) {
                $add($ownMax !== null ? 'rule_max' : 'rule_min', $ownMin !== null && $ownMax !== null
                    ? 'Batas maksimum harus lebih besar dari batas minimum.'
                    : 'Batas ini bertabrakan dengan batas jenis sensor ('.($lo + 0).' – '.($hi + 0).'). Isi juga batas satunya.');
            }
            if (in_array($driver, ['analog', 'digital'], true) && is_numeric($c['pin'] ?? null)) {
                $pin = (int) $c['pin'];
                if (isset($pins[$pin])) {
                    $add('pin', "GPIO{$pin} sudah dipakai sensor lain.");
                } elseif ($pin === $onewirePin) {
                    $add('pin', $oneWireTaken($pin));
                }
                $pins[$pin] = 'io';
            }
            // Temperature and humidity of one DHT share its pin; nothing else may use it.
            if ($driver === 'dht' && is_numeric($c['pin'] ?? null)) {
                $pin = (int) $c['pin'];
                $measure = (string) ($input[$i]['measure'] ?? '');
                if (($pins[$pin] ?? 'dht') !== 'dht') {
                    $add('pin', "GPIO{$pin} sudah dipakai sensor lain.");
                } elseif ($pin === $onewirePin) {
                    $add('pin', $oneWireTaken($pin));
                } elseif (isset($dhtUsed[$pin][$measure])) {
                    $add('pin', "Sensor DHT di GPIO{$pin} (".strtolower(SensorType::MEASURES[$measure] ?? $measure).') sudah dipakai di baris lain.');
                }
                $pins[$pin] = 'dht';
                $dhtUsed[$pin][$measure] = true;
            }
            if ($type->isDigital() && ($c['pull'] ?? 'none') !== 'none' && in_array((int) ($c['pin'] ?? 0), DeviceChannel::NO_PULL_PINS, true)) {
                $add('pull', 'GPIO34–39 tidak punya pull-up/pull-down internal. Pasang resistor luar dan pilih "Tanpa".');
            }
            if ($driver === 'ds18b20' && is_string($c['rom'] ?? null) && $c['rom'] !== '') {
                $rom = strtoupper($c['rom']);
                if (isset($roms[$rom])) {
                    $add('rom', 'Sensor One-Wire ini sudah dipakai di baris lain.');
                }
                $roms[$rom] = true;
            }
            $needs = SensorType::DRIVER_FIRMWARE[$driver];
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
            $channels[] = ['type' => $type, 'driver' => $drivers[$i], 'label' => (string) $c['label'], 'key' => $c['key'] ?? null] + $v;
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
        $before = $device->exists ? $device->sensorConfig() : null;

        $device->fill([
            'name' => $data['name'],
            'location' => $data['location'] ?? null,
            'description' => $data['description'] ?? null,
            'device_type' => 'sensors',
            'reading_interval_ms' => $data['interval_seconds'] * 1000,
            'rule_confirm_seconds' => $data['confirm_seconds'],
            'rule_clear_seconds' => $data['clear_seconds'],
            'rule_online_timeout_seconds' => $data['online_timeout_seconds'],
            'onewire_pin' => $data['onewire_pin'],
        ]);
        $device->is_enabled = $enabled;
        $device->save();

        // Rows that were already saved keep their key; new rows get the next free "sN".
        $existing = $device->channels()->pluck('key')->all();
        $used = [];
        $next = 1;
        $keyFor = function (?string $key) use ($existing, &$used, &$next) {
            if ($key === null || ! in_array($key, $existing, true) || isset($used[$key])) {
                // A new key never reuses one the device has, so histories do not mix.
                while (in_array('s'.$next, $existing, true) || isset($used['s'.$next])) {
                    $next++;
                }
                $key = 's'.$next++;
            }
            $used[$key] = true;

            return $key;
        };

        $channels = collect($data['channels'])->values()->map(function (array $c) use ($keyFor) {
            /** @var SensorType $type */
            $type = $c['type'];
            $driver = $c['driver'] ?? $type->driver;
            $settings = ['decimals' => $type->decimals];
            foreach (self::DRIVER_SETTINGS[$driver] as $key) {
                $settings[$key] = $c[$key] ?? null;
            }
            $settings = match ($driver) {
                'ds18b20' => ['rom' => $settings['rom'] ? strtoupper($settings['rom']) : null] + $settings,
                'analog' => array_merge($settings, ['pin' => (int) $settings['pin']] + array_map('floatval', array_intersect_key($settings, array_flip(['min', 'max', 'v_min', 'v_max', 'divider'])))),
                'digital' => array_merge($settings, ['pin' => (int) $settings['pin'], 'active_low' => (bool) $settings['active_low'], 'alarm_when' => $settings['alarm_when'] ?: null]),
                'dht' => array_merge($settings, ['pin' => (int) $settings['pin']]),
            };

            return [
                'key' => $keyFor($c['key'] ?? null),
                'label' => $c['label'], 'type' => $driver,
                'sensor_type_id' => $type->id, 'unit' => $type->isDigital() ? '' : $c['unit'],
                'settings' => $settings,
                'rule_min' => $type->isDigital() ? null : ($c['rule_min'] ?? null),
                'rule_max' => $type->isDigital() ? null : ($c['rule_max'] ?? null),
            ];
        })->all();

        $keys = array_column($channels, 'key');
        $device->channels()->whereNotIn('key', $keys)->delete();
        foreach ($channels as $position => $channel) {
            $device->channels()->updateOrCreate(['key' => $channel['key']], $channel + ['position' => $position]);
        }
        $device->load('channels');

        return $before === null || $before !== $device->sensorConfig();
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
        $sensors = $channels->values()->map(fn (DeviceChannel $c) => [
            'key' => $c->key, 'sensor_type_id' => $c->sensor_type_id, 'driver' => $c->type, 'label' => $c->label, 'unit' => $c->unit,
            'rule_min' => $c->rule_min, 'rule_max' => $c->rule_max,
        ] + array_diff_key($c->settings ?? [], ['decimals' => true]))->all();

        return [
            'interval_seconds' => intdiv($device->reading_interval_ms ?: 2000, 1000),
            'onewire_pin' => $device->onewire_pin ?: 4,
            'channels' => $sensors,
        ] + $rules;
    }

    /**
     * Starting values for the form, with the sensors filled in from what the
     * board found (see SensorDetection): a new device gets every sensor
     * found; an existing one keeps its sensors that are still found, loses
     * those that are not, and gets new ones added.
     *
     * @return array<string, mixed> formValues() plus dropped / added / notes (lists of text)
     */
    public static function detectedFormValues(Device $device, SensorDetection $detection): array
    {
        $form = self::formValues($device);
        if (! $device->exists) {
            $rows = $detection->newDeviceRows();

            return array_merge($form, ['channels' => $rows['channels'], 'dropped' => [], 'added' => [], 'notes' => $rows['notes']]);
        }

        return array_merge($form, $detection->prefill($form['channels']));
    }
}
