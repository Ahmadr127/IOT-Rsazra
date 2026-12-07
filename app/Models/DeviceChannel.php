<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One sensor input of a device: a DS18B20 probe (by ROM address) or an
// analog pressure transducer (by ADC pin). The device reports a value per
// channel key; type and unit are known here, not sent by the device.
class DeviceChannel extends Model
{
    public const TYPES = [
        'ds18b20' => 'Suhu DS18B20',
        'analog' => 'Tekanan analog (0.5–4.5 V)',
    ];

    /** ADC1 pins; ADC2 cannot be read while Wi-Fi is on. */
    public const ANALOG_PINS = [32, 33, 34, 35, 36, 39];

    protected $fillable = [
        'key', 'label', 'type', 'role', 'settings', 'unit', 'rule_min', 'rule_max', 'position',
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

    /** Ready to send to the board (a probe without an address is not). */
    public function isComplete(): bool
    {
        return match ($this->type) {
            'ds18b20' => is_string($this->settings['rom'] ?? null) && preg_match('/\A[0-9A-F]{16}\z/', $this->settings['rom']) === 1,
            'analog' => in_array((int) ($this->settings['pin'] ?? 0), self::ANALOG_PINS, true),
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
        };
    }
}
