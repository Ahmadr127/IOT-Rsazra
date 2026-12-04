<?php

namespace App\Services;

use App\Models\Setting;
use Throwable;

// System-wide values people change on the Settings page instead of in code
// or .env. Detection rules are per device (see Device::rules()).
class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $values = null;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            // Address devices use to reach the MQTT broker (IP or hostname.local).
            'broker_host' => (string) config('mqtt.public_host', ''),
            'broker_port' => (int) config('mqtt.port', 1883),
            'display_timezone' => (string) config('app.display_timezone', 'Asia/Jakarta'),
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
