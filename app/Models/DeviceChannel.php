<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One sensor input of a device, of a sensor type (see SensorType). The
// column "type" holds the firmware driver: a DS18B20 probe (by ROM address),
// an analog sensor (by ADC pin), a digital on/off input (by GPIO) or one
// value (temperature or humidity) of a DHT sensor (by GPIO). The
// device reports a value per channel key; type and unit are known here, not
// sent by the device.
class DeviceChannel extends Model
{
    /** ADC1 pins; ADC2 cannot be read while Wi-Fi is on. */
    public const ANALOG_PINS = [32, 33, 34, 35, 36, 39];

    /** Pins usable as a digital input (no boot strapping or flash pins). */
    public const DIGITAL_PINS = [4, 13, 14, 16, 17, 18, 19, 21, 22, 23, 25, 26, 27, 32, 33, 34, 35, 36, 39];

    /** Pins a DHT sensor (AM2301/DHT22) can use: any bidirectional pin, no strapping or flash pins. */
    public const DHT_PINS = [4, 13, 14, 16, 17, 18, 19, 21, 22, 23, 25, 26, 27, 32, 33];

    /** Pins the firmware (2.4.0) searches for a DHT sensor by itself. */
    public const DHT_PROBE_PINS = [25, 26, 27];

    /** GPIO34–39 are input-only and have no internal pull resistors. */
    public const NO_PULL_PINS = [34, 35, 36, 39];

    protected $fillable = [
        'sensor_type_id', 'key', 'label', 'type', 'settings', 'unit', 'rule_min', 'rule_max', 'position',
    ];

    /** Its type is needed for the ALARM limits it inherits (alarmLimits). */
    protected $with = ['sensorType'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'rule_min' => 'float',
            'rule_max' => 'float',
            'live_value' => 'float',
            'live_at' => 'datetime',
            'valid_since' => 'datetime',
            'invalid_at' => 'datetime',
            'sims_parameter_id' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function sensorType(): BelongsTo
    {
        return $this->belongsTo(SensorType::class);
    }

    public function isDigital(): bool
    {
        return $this->type === 'digital';
    }

    /**
     * ALARM limits in force, per field: the sensor's own bottom (top) when
     * set, else the bottom (top) of its sensor type, read live (changing the
     * type applies at once to every field a sensor leaves empty). Setting
     * only one own limit keeps inheriting the other. Digital inputs have none.
     *
     * @return array{0: ?float, 1: ?float} [bottom, top]
     */
    public function alarmLimits(): array
    {
        if ($this->isDigital()) {
            return [null, null];
        }
        $type = $this->sensorType;

        return [$this->rule_min ?? $type?->rule_min, $this->rule_max ?? $type?->rule_max];
    }

    /** True when this sensor has no own limits and follows its type for both. */
    public function limitsInherited(): bool
    {
        return $this->rule_min === null && $this->rule_max === null;
    }

    /** Ready to send to the board (a probe without an address is not). */
    public function isComplete(): bool
    {
        return match ($this->type) {
            'ds18b20' => is_string($this->settings['rom'] ?? null) && preg_match('/\A[0-9A-F]{16}\z/', $this->settings['rom']) === 1,
            'analog' => in_array((int) ($this->settings['pin'] ?? 0), self::ANALOG_PINS, true),
            'digital' => in_array((int) ($this->settings['pin'] ?? 0), self::DIGITAL_PINS, true),
            'dht' => in_array((int) ($this->settings['pin'] ?? 0), self::DHT_PINS, true)
                && isset(SensorType::MEASURES[$this->settings['measure'] ?? '']),
            default => false,
        };
    }

    /** @return array<string, mixed> this channel in the device config message */
    public function toConfig(): array
    {
        $s = $this->settings;

        return match ($this->type) {
            'ds18b20' => ['key' => $this->key, 'type' => 'ds18b20', 'rom' => $s['rom']],
            'analog' => [
                'key' => $this->key, 'type' => 'analog', 'pin' => (int) $s['pin'],
                'divider' => (float) ($s['divider'] ?? 1), 'v_min' => (float) ($s['v_min'] ?? 0.5), 'v_max' => (float) ($s['v_max'] ?? 4.5),
                'min' => (float) ($s['min'] ?? 0), 'max' => (float) ($s['max'] ?? 10),
            ],
            'digital' => [
                'key' => $this->key, 'type' => 'digital', 'pin' => (int) $s['pin'],
                'pull' => $s['pull'] ?? 'none', 'active_low' => (bool) ($s['active_low'] ?? false),
            ],
            'dht' => ['key' => $this->key, 'type' => 'dht', 'pin' => (int) $s['pin'], 'measure' => $s['measure']],
        };
    }

    public function decimals(): int
    {
        return (int) ($this->settings['decimals'] ?? 2);
    }

    /** A value of this channel as text, without the unit ("—" when unreadable). */
    public function formatValue(float|int|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if ($this->isDigital()) {
            return (float) $value >= 0.5 ? ($this->settings['on_label'] ?? 'Aktif') : ($this->settings['off_label'] ?? 'Normal');
        }

        return number_format((float) $value, $this->decimals());
    }

    /** Unit shown next to a value; digital inputs have none. */
    public function displayUnit(): string
    {
        return $this->isDigital() ? '' : (string) $this->unit;
    }

    /** data-* attributes that let the live page format new values the same way. */
    public function liveFormatAttributes(): string
    {
        if ($this->isDigital()) {
            return sprintf('data-format="digital" data-on="%s" data-off="%s"',
                e($this->settings['on_label'] ?? 'Aktif'), e($this->settings['off_label'] ?? 'Normal'));
        }

        return sprintf('data-format="%d"', $this->decimals());
    }

    /** "Tampilan" of this sensor: its type's, or the driver default. */
    public function display(): string
    {
        $display = $this->sensorType?->display;

        return in_array($display, SensorType::DRIVER_DISPLAYS[$this->type] ?? [], true)
            ? $display
            : SensorType::defaultDisplay((string) $this->type);
    }

    /**
     * Ends of the gauge scale, from the ALARM limits of this sensor so a
     * reading past a limit sits in the red zone instead of at the end:
     *   both limits: 20% of (top - bottom) beyond each limit;
     *   top only:    from min(0, top - 10) up to 20% of that span above top;
     *   bottom only: span = max(|bottom|, 10), from 20% of span below bottom
     *                up to bottom + span;
     *   no limits:   the calibrated range of an analog sensor, else 0–100.
     * Ends are rounded outwards to a step of one tenth of the span's magnitude.
     *
     * @return array{0: float, 1: float}
     */
    public function gaugeRange(): array
    {
        [$lo, $hi] = $this->alarmLimits();
        if ($lo !== null && $hi !== null && $lo < $hi) {
            $pad = ($hi - $lo) * 0.2;
            $range = [$lo - $pad, $hi + $pad];
        } elseif ($hi !== null && $lo === null) {
            $min = min(0.0, $hi - 10);
            $range = [$min, $hi + ($hi - $min) * 0.2];
        } elseif ($lo !== null && $hi === null) {
            $span = max(abs($lo), 10.0);
            $range = [$lo - $span * 0.2, $lo + $span];
        } else {
            $s = $this->settings ?? [];
            if ($this->type === 'analog' && is_numeric($s['min'] ?? null) && is_numeric($s['max'] ?? null) && (float) $s['min'] !== (float) $s['max']) {
                return [min((float) $s['min'], (float) $s['max']), max((float) $s['min'], (float) $s['max'])];
            }

            return [0.0, 100.0];
        }

        $step = 10 ** (floor(log10($range[1] - $range[0])) - 1);

        return [round(floor(round($range[0] / $step, 6)) * $step, 6), round(ceil(round($range[1] / $step, 6)) * $step, 6)];
    }

    /**
     * Status of this one sensor right now, for the widget colour:
     * OFFLINE when the device is not online, SENSOR_FAULT when unreadable,
     * ALARM outside its limits (or a digital input in its alarm state), else
     * NORMAL. Unlike the device condition there is no confirmation time.
     */
    public function status(bool $online): string
    {
        if (! $online) {
            return 'OFFLINE';
        }
        $v = $this->live_value;
        if ($v === null) {
            return 'SENSOR_FAULT';
        }
        if ($this->isDigital()) {
            $when = $this->settings['alarm_when'] ?? null;
            $active = $v >= 0.5;

            return ($when === 'on' && $active) || ($when === 'off' && ! $active) ? 'ALARM' : 'NORMAL';
        }

        [$lo, $hi] = $this->alarmLimits();

        return ($lo !== null && $v < $lo) || ($hi !== null && $v > $hi) ? 'ALARM' : 'NORMAL';
    }

    /** The alarm rule of this channel as text, for the device page. */
    public function ruleText(): string
    {
        if ($this->isDigital()) {
            return match ($this->settings['alarm_when'] ?? null) {
                'on' => 'ALARM saat '.($this->settings['on_label'] ?? 'aktif'),
                'off' => 'ALARM saat '.($this->settings['off_label'] ?? 'tidak aktif'),
                default => 'Tanpa alarm',
            };
        }
        $n = fn (?float $v) => $v === null ? '—' : (string) ($v + 0);

        [$lo, $hi] = $this->alarmLimits();
        $loInherited = $this->rule_min === null && $lo !== null;
        $hiInherited = $this->rule_max === null && $hi !== null;
        $from = match (true) {
            $this->limitsInherited() && ($loInherited || $hiInherited) => ' (ikut jenis)',
            $loInherited => ' (bawah ikut jenis)',
            $hiInherited => ' (atas ikut jenis)',
            default => '',
        };

        return "{$n($lo)} – {$n($hi)} {$this->unit}{$from}";
    }
}
