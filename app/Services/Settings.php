<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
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
            // Wi-Fi that boards set up over USB ("Pasang via USB") join. The
            // password is stored encrypted (see newDeviceWifiPassword()).
            'new_device_wifi_ssid' => '',
            'new_device_wifi_password' => '',
            // "Integrasi SIMS" (App\Services\SimsIntegration): boards send their
            // readings to SIMS themselves at these two WIB times.
            'sims_enabled' => false,
            'sims_base_url' => '',
            'sims_time_pagi' => '09:00',
            'sims_time_sore' => '15:00',
        ];
    }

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

    public function newDeviceWifiPassword(): string
    {
        $stored = (string) $this->get('new_device_wifi_password');
        if ($stored === '') {
            return '';
        }
        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return '';
        }
    }

    public static function encryptWifiPassword(string $password): string
    {
        return $password === '' ? '' : Crypt::encryptString($password);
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
