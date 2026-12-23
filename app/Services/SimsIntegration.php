<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Services\Mqtt\BrokerAccounts;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

// "Integrasi SIMS": the board sends its readings to SIMS by itself.
//
//   website ── <prefix>/<id>/sims (QoS 1, NOT retained) ──▶ board stores it in NVS
//   {"v","on","url","user","pass","titik","lokasi","pagi","sore","map":[{"k","p"}]}
//   board ── at "pagi"/"sore" (WIB, NTP): POST {url}/api/login (token kept until
//            it expires or SIMS answers 401), POST {url}/api/data-suhu
//   board ── /info "sims":{"v","on","clock","last":{...}} ──▶ "Terakhir kirim ke SIMS"
//
// The setup is not retained, so the SIMS password never sits in the broker's
// store: when /info shows another version than the current one, it is sent
// again (the board announces on every connect and every 30 s).
// "Kirim pagi" / "Kirim sore" = {"cmd":"sims_test","slot":"pagi"|"sore"} on /cmd (not retained).
class SimsIntegration
{
    /** First firmware that knows the /sims topic. */
    public const MIN_FIRMWARE = '2.5.0';

    /** First firmware that obeys the slot of a manual send; older ones pick it from their clock. */
    public const MIN_FIRMWARE_SLOT = '2.5.2';

    public const SLOTS = ['pagi', 'sore'];

    public const DEFAULT_PAGI = '09:00';

    public const DEFAULT_SORE = '15:00';

    /**
     * SIMS parameter_suhu_id values this site knows, with the sensor units
     * that fit them, so a temperature sensor cannot be sent as humidity.
     * Other IDs are accepted as typed.
     */
    public const KNOWN_PARAMETERS = [
        1 => ['name' => 'Suhu Ruangan', 'units' => ['°C']],
        2 => ['name' => 'Kelembapan', 'units' => ['%RH', '%']],
    ];

    /** Base URL pointing at the board itself (127.0.0.1, localhost). */
    public static function isLoopback(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        return $host === 'localhost' || str_ends_with($host, '.localhost') || str_starts_with($host, '127.') || $host === '::1' || $host === '0.0.0.0';
    }

    public function __construct(private BrokerAccounts $broker, private Settings $settings) {}

    public function globallyEnabled(): bool
    {
        return (bool) $this->settings->get('sims_enabled') && $this->baseUrl() !== '';
    }

    public function baseUrl(): string
    {
        return rtrim((string) $this->settings->get('sims_base_url'), '/');
    }

    public static function encryptPassword(string $password): string
    {
        return Crypt::encryptString($password);
    }

    public static function password(Device $device): string
    {
        if (! filled($device->sims_password)) {
            return '';
        }
        try {
            return Crypt::decryptString($device->sims_password);
        } catch (DecryptException) {
            return '';
        }
    }

    public static function hasAccount(Device $device): bool
    {
        return filled($device->sims_username) && filled($device->sims_password);
    }

    /** @return list<array{k: string, p: int}> sensors that go to SIMS */
    public static function mapping(Device $device): array
    {
        return $device->channels
            ->filter(fn (DeviceChannel $c) => $c->sims_parameter_id !== null)
            ->map(fn (DeviceChannel $c) => ['k' => $c->key, 'p' => (int) $c->sims_parameter_id])
            ->values()->all();
    }

    public static function firmwareSupports(Device $device): bool
    {
        return is_string($device->firmware_version) && version_compare($device->firmware_version, self::MIN_FIRMWARE, '>=');
    }

    /** Device has everything it needs to send (account, location, at least one sensor). */
    public static function deviceComplete(Device $device): bool
    {
        return self::hasAccount($device) && $device->sims_titik_pantau_id && $device->sims_lokasi_id && self::mapping($device) !== [];
    }

    /**
     * What the board gets, without the version.
     *
     * @return array<string, mixed>
     */
    public function payload(Device $device): array
    {
        if (! $this->globallyEnabled() || ! $device->sims_enabled || ! self::deviceComplete($device)) {
            return ['on' => false];
        }

        return [
            'on' => true,
            'url' => $this->baseUrl(),
            'user' => (string) $device->sims_username,
            'pass' => self::password($device),
            'titik' => (int) $device->sims_titik_pantau_id,
            'lokasi' => (int) $device->sims_lokasi_id,
            'pagi' => (string) ($this->settings->get('sims_time_pagi') ?: self::DEFAULT_PAGI),
            'sore' => (string) ($this->settings->get('sims_time_sore') ?: self::DEFAULT_SORE),
            'map' => self::mapping($device),
        ];
    }

    /**
     * Version of a payload: CRC32 of it with the password hashed, so the
     * board's /info never carries anything derived cheaply from the password.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function version(array $payload): int
    {
        if (isset($payload['pass'])) {
            $payload['pass'] = hash('sha256', $payload['pass']);
        }

        // 31 bits: firmware 2.5.0 reads "v" as a signed int and gets 0 for
        // anything larger, which made it look like a board that never applied it.
        return (crc32(json_encode($payload)) & 0x7FFFFFFF) ?: 1;
    }

    /** @return array<string, mixed> the message for the board */
    public function message(Device $device): array
    {
        $payload = $this->payload($device);

        return ['v' => self::version($payload)] + $payload;
    }

    public function expectedVersion(Device $device): int
    {
        return self::version($this->payload($device));
    }

    // Sends the setup to the board (not retained; see the class comment).
    public function publish(Device $device): void
    {
        if (! $device->isAdopted() || ! $this->broker->isConfigured()) {
            return;
        }
        $prefix = config('mqtt.topic_prefix');
        $this->broker->publish("{$prefix}/{$device->identifier}/sims", json_encode($this->message($device), JSON_UNESCAPED_SLASHES));
    }

    /** After a change on the Settings page: every device that has (or had) a SIMS account. */
    public function publishAll(): int
    {
        $count = 0;
        Device::query()->with('channels')->whereNotNull('sims_username')->get()->each(function (Device $device) use (&$count) {
            $this->publish($device);
            $count++;
        });

        return $count;
    }

    /** The slot a board older than MIN_FIRMWARE_SLOT picks by itself right now. */
    public function clockSlot(): string
    {
        $sore = (string) ($this->settings->get('sims_time_sore') ?: self::DEFAULT_SORE);

        return now('Asia/Jakarta')->format('H:i') < $sore ? 'pagi' : 'sore';
    }

    /** False when the board would ignore the asked slot and overwrite the other one. */
    public function canSendTo(Device $device, string $slot): bool
    {
        return version_compare((string) $device->firmware_version, self::MIN_FIRMWARE_SLOT, '>=') || $slot === $this->clockSlot();
    }

    // Manual send: the board sends now to this slot of today, without changing its schedule.
    public function requestTest(Device $device, string $slot): void
    {
        $prefix = config('mqtt.topic_prefix');
        $this->broker->publish("{$prefix}/{$device->identifier}/cmd", json_encode(['cmd' => 'sims_test', 'slot' => $slot]));
    }

    /**
     * The "sims" part of the board's /info (firmware 2.5.0). Stores what it
     * reports and sends the setup again when the board has another version.
     */
    public function recordInfo(Device $device, string $message): void
    {
        $data = json_decode($message, true);
        if (! is_array($data) || ! is_array($sims = $data['sims'] ?? null)) {
            return;
        }

        $board = [
            'v' => is_int($sims['v'] ?? null) && $sims['v'] >= 0 ? $sims['v'] : 0,
            'on' => ($sims['on'] ?? false) === true,
            'clock' => ($sims['clock'] ?? false) === true,
            'last' => self::parseLast($sims['last'] ?? null),
        ];
        $changed = $board != $device->sims_board;
        $fill = ['sims_board' => $board, 'sims_board_at' => now()];
        $last = $board['last'];
        if ($last && $last['ok'] && $last['at'] !== null) {
            $at = Carbon::createFromTimestamp($last['at']);
            if (! $device->sims_last_success_at || $at->gt($device->sims_last_success_at)) {
                $fill['sims_last_success_at'] = $at;
            }
        }
        $device->forceFill($fill)->save();

        // A board without an account that has nothing either: nothing to send.
        $nothingToDo = ! filled($device->sims_username) && ! $board['on'];
        if (! $nothingToDo && $board['v'] !== $this->expectedVersion($device)) {
            try {
                $this->publish($device);
            } catch (Throwable $e) {
                Log::error("Sending SIMS setup to {$device->identifier} failed: ".$e->getMessage());
            }
        }
        if ($changed) {
            LiveFeed::notify($device, 'status');
        }
    }

    /** @return array{at: ?int, slot: string, date: ?string, ok: bool, code: int, msg: string, test: bool, try: int}|null */
    private static function parseLast(mixed $last): ?array
    {
        if (! is_array($last)) {
            return null;
        }
        $at = $last['at'] ?? null;
        $date = $last['date'] ?? null;

        return [
            // Before the board's clock is set it reports 0.
            'at' => is_int($at) && $at > 1_600_000_000 ? $at : null,
            'slot' => in_array($last['slot'] ?? null, ['pagi', 'sore'], true) ? $last['slot'] : '',
            'date' => is_string($date) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) ? $date : null,
            'ok' => ($last['ok'] ?? false) === true,
            'code' => is_int($last['code'] ?? null) ? $last['code'] : 0,
            'msg' => is_string($last['msg'] ?? null) ? mb_substr($last['msg'], 0, 120) : '',
            'test' => ($last['test'] ?? false) === true,
            'try' => is_int($last['try'] ?? null) ? max(0, min(99, $last['try'])) : 0,
        ];
    }

    /**
     * For the device page: why the board does or does not send.
     *
     * @return array{state: string, text: string}
     */
    public function state(Device $device): array
    {
        if (! filled($device->sims_username)) {
            return ['state' => 'none', 'text' => 'Belum diatur.'];
        }
        if (! $this->globallyEnabled()) {
            return ['state' => 'off', 'text' => 'Integrasi SIMS dimatikan atau alamat SIMS kosong di Pengaturan sistem.'];
        }
        if (! $device->sims_enabled) {
            return ['state' => 'off', 'text' => 'Pengiriman ke SIMS dimatikan untuk perangkat ini.'];
        }
        if (! self::deviceComplete($device)) {
            return ['state' => 'incomplete', 'text' => 'Akun, titik pantau, lokasi, atau parameter sensor belum lengkap.'];
        }
        if (! self::firmwareSupports($device)) {
            return ['state' => 'firmware', 'text' => 'Papan perlu firmware '.self::MIN_FIRMWARE.' atau lebih baru (sekarang '.($device->firmware_version ?: '?').'). Pasang ulang lewat "Pasang via USB".'];
        }
        $board = $device->sims_board;
        if (! is_array($board) || ($board['v'] ?? null) !== $this->expectedVersion($device)) {
            return ['state' => 'waiting', 'text' => 'Pengaturan belum diterima papan. Dikirim otomatis saat papan tersambung.'];
        }
        if (! ($board['clock'] ?? false)) {
            return ['state' => 'clock', 'text' => 'Jam papan belum tersinkron (NTP atau jam server SIMS), jadwal belum berjalan.'];
        }

        return ['state' => 'active', 'text' => 'Aktif: dikirim pukul '.$this->settings->get('sims_time_pagi').' (pagi) dan '.$this->settings->get('sims_time_sore').' (sore) WIB.'];
    }
}
