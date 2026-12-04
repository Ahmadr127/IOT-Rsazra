<?php

namespace App\Services;

use App\Models\Setting;
use Throwable;

// Values people change on the Settings page instead of in code or .env.
// The detection rules are applied on the server to every device's readings.
class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $values = null;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            // Address devices use to reach the MQTT broker (IP or hostname.local).
            'broker_host' => (string) env('MQTT_PUBLIC_HOST', ''),
            'broker_port' => (int) config('mqtt.port', 1883),
            'display_timezone' => (string) config('app.display_timezone', 'Asia/Jakarta'),
            'online_timeout_seconds' => (int) config('devices.online_timeout_seconds', 120),
            // Condition rules, evaluated by DeviceIngest.
            'temp_high' => 30.0,
            'delta_min' => 3.0,
            'confirm_seconds' => 5,
            'clear_seconds' => 5,
        ];
    }

    public const TIMEZONES = [
        'Asia/Jakarta' => 'WIB (Asia/Jakarta)',
        'Asia/Makassar' => 'WITA (Asia/Makassar)',
        'Asia/Jayapura' => 'WIT (Asia/Jayapura)',
    ];

    // Long-running processes (mqtt:listen) re-read the table this often, so a
    // change on the Settings page takes effect without a restart.
    private const CACHE_SECONDS = 10;

    private float $loadedAt = 0;

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->values === null || microtime(true) - $this->loadedAt > self::CACHE_SECONDS) {
            $this->loadedAt = microtime(true);
            $stored = [];
            try {
                $stored = Setting::query()->pluck('value', 'key')->all();
            } catch (Throwable) {
                // Table not migrated yet (fresh install or tests): use defaults.
            }
            $this->values = array_merge(self::defaults(), array_intersect_key($stored, self::defaults()));
        }

        return $this->values;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        foreach (array_intersect_key($values, self::defaults()) as $key => $value) {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }
        $this->values = null;
    }
}
