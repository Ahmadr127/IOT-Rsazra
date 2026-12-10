<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// A kind of sensor that can be picked for a device ("Jenis sensor"). It is a
// template: a new sensor copies its unit, defaults and alarm limits, and
// can then be adjusted per device. The driver must be one the firmware has;
// a sensor that needs a new protocol needs new firmware first.
//   ds18b20: one-wire temperature probe, chosen by its ROM address.
//   analog:  any sensor with a linear voltage output, on an ADC1 pin.
//            settings: v_min, v_max (sensor volts), min, max (value at
//            v_min / v_max), divider (sensor volts / pin volts).
//   digital: an on/off contact (door, leak, float switch). Value 1 = active.
//            settings: pull (up|down|none), active_low, on_label,
//            off_label, alarm_when (on|off|null).
//   dht:     AM2301 / DHT21 / DHT22 on one data pin (firmware 2.4.0); one
//            sensor gives temperature and humidity. settings: measure
//            (temperature|humidity). The board finds it by itself. A
//            temperature sensor of a One-Wire type (e.g. "Suhu") may also be
//            read from a DHT: the device channel's own type is then "dht".
class SensorType extends Model
{
    public const DRIVERS = [
        'ds18b20' => 'One-Wire (suhu digital)',
        'analog' => 'Analog (0–5V)',
        'digital' => 'Digital (on/off)',
        'dht' => 'DHT (suhu+kelembapan)',
    ];

    public const DRIVER_HINTS = [
        'ds18b20' => 'Probe suhu digital One-Wire, misalnya DS18B20. Dipilih dari probe yang dilaporkan papan; beberapa probe berbagi satu pin data.',
        'analog' => 'Sensor apa pun yang keluarannya tegangan dan berubah lurus (linear) terhadap nilai ukur: tekanan, kelembapan, arus, gas, level. Dibaca di GPIO32–39.',
        'digital' => 'Kontak on/off: saklar pintu (reed), sensor bocor air, float switch, relay alarm. Nilai 1 = aktif, 0 = tidak aktif.',
        'dht' => 'Sensor AM2301 / DHT21 / DHT22: satu kabel data memberi suhu dan kelembapan. Papan mendeteksinya sendiri di GPIO25, 26 atau 27.',
    ];

    /** Lowest firmware version that knows each driver. */
    public const DRIVER_FIRMWARE = [
        'ds18b20' => '2.0.0',
        'analog' => '2.0.0',
        'digital' => '2.1.0',
        'dht' => '2.4.0',
    ];

    /** What a DHT sensor channel reports. */
    public const MEASURES = [
        'temperature' => 'Suhu',
        'humidity' => 'Kelembapan',
    ];

    public const PULLS = [
        'up' => 'Pull-up internal',
        'down' => 'Pull-down internal',
        'none' => 'Tanpa (resistor luar)',
    ];

    public const ALARM_WHEN = [
        'on' => 'Saat aktif',
        'off' => 'Saat tidak aktif',
    ];

    /** Defaults for each driver when a type is created. */
    public const DRIVER_DEFAULTS = [
        'ds18b20' => ['unit' => '°C', 'decimals' => 2, 'settings' => []],
        'analog' => ['unit' => '', 'decimals' => 2, 'settings' => ['min' => 0, 'max' => 100, 'v_min' => 0, 'v_max' => 3.3, 'divider' => 1]],
        'digital' => ['unit' => null, 'decimals' => 0, 'settings' => ['pull' => 'up', 'active_low' => false, 'on_label' => 'Aktif', 'off_label' => 'Normal', 'alarm_when' => 'on']],
        'dht' => ['unit' => '%RH', 'decimals' => 1, 'settings' => ['measure' => 'humidity']],
    ];

    /**
     * "Tampilan": how sensors of a type are drawn on the Dashboard and the
     * device page.
     *   gauge:  half-circle gauge with a needle; green / yellow / red zones
     *           from the ALARM limits (see App\Support\SensorWidget).
     *   number: big number with unit, coloured by status.
     *   lamp:   on/off lamp and a 24-hour timeline of its changes.
     *   chart:  small line chart of the last 24 hours.
     */
    public const DISPLAYS = [
        'gauge' => 'Gauge',
        'number' => 'Angka',
        'lamp' => 'Lampu status',
        'chart' => 'Grafik',
    ];

    public const DISPLAY_HINTS = [
        'gauge' => 'Jarum setengah lingkaran dengan zona hijau / kuning / merah dari batas ALARM.',
        'number' => 'Angka besar dengan satuan, warna mengikuti status.',
        'lamp' => 'Lampu nyala / mati dan garis waktu perubahannya dalam 24 jam.',
        'chart' => 'Grafik garis kecil 24 jam terakhir.',
    ];

    /** Displays that make sense for each driver; the first is the default. */
    public const DRIVER_DISPLAYS = [
        'ds18b20' => ['gauge', 'number', 'chart'],
        'analog' => ['gauge', 'number', 'chart'],
        'digital' => ['lamp', 'number'],
        'dht' => ['gauge', 'number', 'chart'],
    ];

    protected $fillable = ['name', 'driver', 'unit', 'decimals', 'settings', 'rule_min', 'rule_max', 'description', 'display'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'decimals' => 'integer',
            'rule_min' => 'float',
            'rule_max' => 'float',
        ];
    }

    protected static function booted(): void
    {
        // A type made without a display (seeders, older code) gets its driver's default.
        static::saving(function (self $type) {
            if (! in_array($type->display, self::DRIVER_DISPLAYS[$type->driver] ?? [], true)) {
                $type->display = self::defaultDisplay((string) $type->driver);
            }
        });
    }

    public static function defaultDisplay(string $driver): string
    {
        return (self::DRIVER_DISPLAYS[$driver] ?? self::DRIVER_DISPLAYS['analog'])[0];
    }

    public function channels(): HasMany
    {
        return $this->hasMany(DeviceChannel::class);
    }

    public function isDigital(): bool
    {
        return $this->driver === 'digital';
    }

    /** The first One-Wire temperature type, used for the probes of AC temperature devices. */
    public static function defaultTemperature(): ?self
    {
        return self::query()->where('driver', 'ds18b20')->orderBy('id')->first();
    }

    /** The first DHT humidity type ("Kelembapan"), used for detected DHT sensors. */
    public static function defaultHumidity(): ?self
    {
        return self::query()->where('driver', 'dht')->orderBy('id')->get()
            ->first(fn (self $t) => ($t->settings['measure'] ?? 'humidity') === 'humidity');
    }

    /**
     * Values a new sensor of this type starts with in the device form.
     *
     * @return array<string, mixed>
     */
    public function channelDefaults(): array
    {
        return [
            'sensor_type_id' => $this->id,
            'label' => $this->name,
            'unit' => $this->unit ?? '',
            // Empty: the sensor follows this type's ALARM limits live.
            'rule_min' => null,
            'rule_max' => null,
        ] + ($this->settings ?? []);
    }

    /** @return array<string, mixed> what the device form needs to know about this type */
    public function toForm(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'driver' => $this->driver,
            'defaults' => $this->channelDefaults(),
            'rule_min' => $this->rule_min,
            'rule_max' => $this->rule_max,
        ];
    }
}
