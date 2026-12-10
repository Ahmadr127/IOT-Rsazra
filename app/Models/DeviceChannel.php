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

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'rule_min' => 'float',
            'rule_max' => 'float',
            'live_value' => 'float',
            'live_at' => 'datetime',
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
     * Ends of the gauge scale. Set on the sensor type ("Rentang min/maks"),
     * else automatic: the calibrated range of an analog sensor, else around
     * the ALARM limits, else 0–100. Automatic ends are rounded outwards.
     *
     * @return array{0: float, 1: float}
     */
    public function gaugeRange(): array
    {
        $min = $this->sensorType?->range_min;
        $max = $this->sensorType?->range_max;
        if ($min !== null && $max !== null && $min < $max) {
            return [(float) $min, (float) $max];
        }

        $s = $this->settings ?? [];
        if ($this->type === 'analog' && is_numeric($s['min'] ?? null) && is_numeric($s['max'] ?? null) && (float) $s['min'] !== (float) $s['max']) {
            $auto = [min((float) $s['min'], (float) $s['max']), max((float) $s['min'], (float) $s['max'])];
        } else {
            $lo = $this->rule_min;
            $hi = $this->rule_max;
            if ($lo !== null && $hi !== null) {
                $pad = ($hi - $lo) / 2;
                $auto = [$lo - $pad, $hi + $pad];
            } elseif ($hi !== null) {
                $span = max(abs($hi), 10);
                $auto = [$hi - $span, $hi + $span / 4];
            } elseif ($lo !== null) {
                $span = max(abs($lo), 10);
                $auto = [$lo - $span / 4, $lo + $span];
            } else {
                $auto = [0.0, 100.0];
            }
            $auto = [floor($auto[0]), ceil($auto[1])];
        }

        // One end set by hand still counts when it fits.
        if ($min !== null && $min < $auto[1]) {
            $auto[0] = (float) $min;
        }
        if ($max !== null && $max > $auto[0]) {
            $auto[1] = (float) $max;
        }

        return $auto;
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

        return ($this->rule_min !== null && $v < $this->rule_min) || ($this->rule_max !== null && $v > $this->rule_max)
            ? 'ALARM' : 'NORMAL';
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

        return "{$n($this->rule_min)} – {$n($this->rule_max)} {$this->unit}";
    }
}
