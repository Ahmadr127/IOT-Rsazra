<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Throwable;

// The Wi-Fi this server laptop is on right now, shown on the Settings page
// next to the Wi-Fi new boards are set up with, so a mismatch is easy to spot.
// Windows only (netsh); elsewhere, or when netsh fails, the answer is null.
class HostWifi
{
    private const CACHE_SECONDS = 60;

    private const TIMEOUT_SECONDS = 3;

    public function currentSsid(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }

        // Cache an empty string for "unknown" so a failing netsh is not re-run on every page load.
        $ssid = Cache::remember('host_wifi_ssid', self::CACHE_SECONDS, fn () => $this->query() ?? '');

        return $ssid === '' ? null : $ssid;
    }

    private function query(): ?string
    {
        try {
            $process = new Process(['netsh', 'wlan', 'show', 'interfaces']);
            $process->setTimeout(self::TIMEOUT_SECONDS);
            $process->run();
            if (! $process->isSuccessful()) {
                return null;
            }

            return self::parseSsid($process->getOutput());
        } catch (Throwable) {
            return null;
        }
    }

    // First "SSID : name" line of `netsh wlan show interfaces` (BSSID lines are skipped).
    public static function parseSsid(string $output): ?string
    {
        if (preg_match('/^\s*SSID\s*:\s*(.+?)\s*$/mi', $output, $m)) {
            return $m[1] !== '' ? $m[1] : null;
        }

        return null;
    }
}
