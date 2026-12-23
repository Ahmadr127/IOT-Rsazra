<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Models\PendingDevice;
use App\Models\RegistrationCancellation;
use App\Services\Mqtt\BrokerAccounts;
use App\Support\DeviceSetup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

// Adoption of new boards and the sensor setup sent to adopted ones.
//
//   board ── <lobby>/hello/<claim> ──▶ website: "Perangkat baru menunggu"
//   admin clicks Daftarkan ──▶ broker login created ──▶ <lobby>/reply/<claim>
//   {"id","token"} (retained) ──▶ board restarts as the device ──▶ /status
//   "online" ──▶ retained reply removed.
//
// The sensor setup goes retained on <prefix>/<id>/config; the board reports
// the version it applied in /info, and a mismatch is sent again.
class DeviceAdoption
{
    // Device topics the broker keeps a retained message on.
    public const RETAINED_TOPICS = ['cmd', 'config', 'status', 'info'];

    // A registered board normally leaves the lobby within seconds. Still
    // announcing itself after this long means it did not get its login.
    public const LOGIN_RESEND_AFTER_SECONDS = 20;

    // At most one resend (and lobby reconnect) per device in this time.
    public const LOGIN_RESEND_EVERY_SECONDS = 60;

    public function __construct(private BrokerAccounts $broker) {}

    /** @return array<string, array<int, mixed>> */
    public static function announcementRules(): array
    {
        return [
            'mac' => ['required', 'string', 'regex:/\A[0-9A-F]{2}(:[0-9A-F]{2}){5}\z/i'],
            'fw' => ['nullable', 'string', 'max:20'],
            'code' => ['nullable', 'string', 'max:4'],
            'cfg' => ['nullable', 'integer', 'min:0'],
            'probes' => ['nullable', 'array', 'max:10'],
            'probes.*.rom' => ['required', 'string', 'regex:/\A[0-9A-F]{16}\z/i'],
            'probes.*.t' => ['nullable', 'numeric', 'between:-55,125'],
        ];
    }

    /**
     * DHT sensors the board found (firmware 2.4.0). Checked apart from the
     * rest, so a bad entry is skipped instead of dropping the whole report.
     * Null when the board does not search for DHT sensors (older firmware).
     *
     * @return array{dht: list<array{pin: int, model: string, t: ?float, h: ?float}>, dht_scan: list<int>}|null
     */
    private static function parseDht(mixed $data): ?array
    {
        if (! is_array($data) || ! is_array($data['dht'] ?? null)) {
            return null;
        }
        $dht = [];
        foreach (array_slice($data['dht'], 0, 8) as $d) {
            $valid = is_array($d) && Validator::make($d, [
                'pin' => ['required', 'integer', Rule::in(DeviceChannel::DHT_PINS)],
                'model' => ['nullable', 'string', 'max:20'],
                't' => ['nullable', 'numeric', 'between:-40,80'],
                'h' => ['nullable', 'numeric', 'between:0,100'],
            ])->passes();
            if ($valid && ! in_array((int) $d['pin'], array_column($dht, 'pin'), true)) {
                $dht[] = [
                    'pin' => (int) $d['pin'],
                    'model' => is_string($d['model'] ?? null) && $d['model'] !== '' ? $d['model'] : 'DHT',
                    't' => isset($d['t']) ? round((float) $d['t'], 1) : null,
                    'h' => isset($d['h']) ? round((float) $d['h'], 1) : null,
                ];
            }
        }
        $scan = array_values(array_filter(is_array($data['dht_scan'] ?? null) ? $data['dht_scan'] : [], fn ($p) => is_int($p) && in_array($p, DeviceChannel::DHT_PINS, true)));

        return ['dht' => $dht, 'dht_scan' => $scan];
    }

    /** @return array{mac: string, fw: ?string, code: ?string, cfg: ?int, probes: list<array{rom: string, t: ?float}>, dht: ?array}|null */
    private function parseAnnouncement(string $message): ?array
    {
        $data = json_decode($message, true);
        $validator = Validator::make(is_array($data) ? $data : [], self::announcementRules());
        if ($validator->fails()) {
            return null;
        }
        $dht = self::parseDht(json_decode($message, true));
        $data = $validator->validated();

        return [
            'dht' => $dht,
            'mac' => strtoupper($data['mac']),
            'fw' => $data['fw'] ?? null,
            'code' => isset($data['code']) ? strtoupper($data['code']) : null,
            'cfg' => isset($data['cfg']) ? (int) $data['cfg'] : null,
            'probes' => collect($data['probes'] ?? [])
                ->map(fn ($p) => ['rom' => strtoupper($p['rom']), 't' => isset($p['t']) ? round((float) $p['t'], 2) : null])
                ->values()->all(),
        ];
    }

    /** What the board found, as stored in the hardware column (see App\Support\SensorDetection). */
    private static function hardware(array $announcement): array
    {
        return ['probes' => $announcement['probes']] + ($announcement['dht'] ?? []);
    }

    // A board in the lobby announced itself (every 30 s while waiting).
    public function recordHello(string $claim, string $message): ?PendingDevice
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $claim) !== 1 || ! ($hello = $this->parseAnnouncement($message))) {
            return null;
        }

        // A registered board whose login the broker refuses asks whether its
        // device still exists (firmware 2.4.1). It is not a new board.
        $checkedId = json_decode($message, true)['device_id'] ?? null;
        if (is_string($checkedId) && $checkedId !== '') {
            $this->answerLoginCheck($claim, $hello['mac'], $checkedId);

            return null;
        }

        // A board that was registered but is still in the lobby: it never got
        // its login. Not a new board, so it is not listed again.
        $awaiting = Device::query()->whereNotNull('adoption_claim')->where('release_pending', false)
            ->where(fn ($q) => $q->where('adoption_claim', $claim)->orWhere('mac_address', $hello['mac']))
            ->first();
        if ($awaiting) {
            PendingDevice::query()->where('mac_address', $hello['mac'])->delete();
            $this->resendLogin($awaiting, $claim);
            LiveFeed::notifyLobby('status');

            return null;
        }

        // A board that was released ("Lepas perangkat") is back in the lobby:
        // its old login and the retained reset command can go now.
        $released = Device::query()->where('mac_address', $hello['mac'])->where('release_pending', true)->first();
        if ($released) {
            $this->finishRelease($released);
        }

        $pending = PendingDevice::query()->where('claim', $claim)->first();
        if (! $pending && PendingDevice::query()->count() >= PendingDevice::MAX_WAITING) {
            Log::warning("Lobby full; ignored board {$hello['mac']}.");

            return null;
        }

        // Same board with a new claim (it was reset): keep only the newest entry.
        PendingDevice::query()->where('mac_address', $hello['mac'])->where('claim', '!=', $claim)->delete();

        $isNew = $pending === null;
        $pending ??= new PendingDevice(['claim' => $claim, 'first_seen_at' => now()]);
        $pending->fill([
            'mac_address' => $hello['mac'],
            'code' => $hello['code'] ?? strtoupper(substr($claim, -4)),
            'firmware_version' => $hello['fw'],
            'hardware' => self::hardware($hello),
            'last_seen_at' => now(),
        ])->save();

        LiveFeed::notifyLobby($isNew ? 'event' : 'status');

        return $pending;
    }

    /**
     * Sends a registered board, still in the lobby, a fresh login. Two ways
     * to end up here:
     * - The board was connected while the broker refused its subscription to
     *   its reply topic (for example before `mqtt:setup` fixed the lobby
     *   ACLs). A subscription is only checked when it is made, so the board
     *   never sees the reply until it reconnects: the lobby account is
     *   briefly disabled, which disconnects every lobby board, and they
     *   reconnect and subscribe again by themselves.
     * - The board got a new claim before it read the reply (reinstalled over
     *   USB, or factory reset): same MAC, new claim. The login moves to it.
     * A new token is made each time, since only its hash is stored and the
     * retained reply may be gone (broker restarted without persistence).
     * Trade-off: until the board first logs in, a lobby client that copies
     * its MAC could receive this login. Only the lobby password allows that.
     */
    private function resendLogin(Device $device, string $claim): void
    {
        if (! $this->broker->isConfigured()
            || $device->adopted_at?->gt(now()->subSeconds(self::LOGIN_RESEND_AFTER_SECONDS))
            || ! Cache::add("login-resend:{$device->getKey()}", true, self::LOGIN_RESEND_EVERY_SECONDS)) {
            return;
        }

        try {
            $token = bin2hex(random_bytes(32));
            $oldClaim = $device->adoption_claim;
            $this->broker->syncDevice($device, $token);
            $device->forceFill(['api_token_hash' => hash('sha256', $token), 'adoption_claim' => $claim])->save();
            if ($oldClaim !== $claim) {
                $this->broker->publish($this->replyTopic($oldClaim), '', retain: true);
            }
            $this->broker->publish($this->replyTopic($claim), json_encode(['id' => $device->identifier, 'token' => $token]), retain: true);
            if ($oldClaim === $claim) {
                $this->broker->reconnectLobby();
            }
            Log::info("Board {$device->mac_address} was still in the lobby after registering as {$device->identifier}; sent its login again.");
        } catch (Throwable $e) {
            Log::error("Resending the login of {$device->identifier} failed: ".$e->getMessage());
        }
    }

    /**
     * Tells a board to forget its login when that login belongs to no device
     * any more: the device was deleted ("Hapus"), released, or moved to
     * another board ("Gantikan papan"). The board then comes back as a new
     * board. Otherwise there is no answer and the board keeps its login: a
     * disabled device, or a broker that refuses logins for a while, must
     * never make a board lose it.
     */
    public function answerLoginCheck(string $claim, string $mac, string $deviceId): bool
    {
        if (mb_strlen($deviceId) > 40 || ! $this->broker->isConfigured()) {
            return false;
        }
        $device = Device::query()->where('identifier', $deviceId)->first();
        $gone = ! $device
            || $device->release_pending
            || ($device->mac_address !== null && strcasecmp($device->mac_address, $mac) !== 0);
        // Registered but never logged in, and the broker refuses the login the
        // board holds: its token was replaced after it left the lobby (a late
        // hello made resendLogin issue a new one). Nothing is lost by letting
        // it forget: it returns with a new claim and the same MAC, and
        // resendLogin hands it a fresh login (see recordHello).
        $neverLoggedIn = $device
            && ! $gone
            && $device->is_enabled
            && $device->adoption_claim !== null
            && $device->mac_address !== null;
        if (! $gone && ! $neverLoggedIn) {
            return false;
        }
        if ($neverLoggedIn) {
            Log::warning("Board {$mac} of {$deviceId} never logged in and its login is refused; told it to forget it so it gets a new one.");
        } else {
            Log::info("Board {$mac} still holds the login of {$deviceId}, which it no longer owns; told it to forget it.");
        }
        // Not retained: the board is listening right now, and a later board
        // with this claim must not get it.
        $this->broker->publish($this->replyTopic($claim), json_encode(['forget' => $deviceId]));

        return true;
    }

    // An adopted device reported its hardware (/info, retained).
    public function recordInfo(Device $device, string $message): void
    {
        if (! $info = $this->parseAnnouncement($message)) {
            return;
        }

        // The MAC is unique; a clash means a record still holds this board.
        $macTaken = Device::query()->where('mac_address', $info['mac'])->whereKeyNot($device->getKey())->exists();
        // Firmware 2.3.0: Wi-Fi network and signal, why and when it started.
        $data = json_decode($message, true);
        $uptime = $data['uptime'] ?? null;
        $boot = $data['boot'] ?? null;
        $rssi = $data['rssi'] ?? null;
        $ssid = $data['ssid'] ?? null;
        $device->forceFill(array_filter([
            'wifi_rssi' => is_int($rssi) && $rssi >= -120 && $rssi <= 0 ? $rssi : null,
            'wifi_ssid' => is_string($ssid) && $ssid !== '' ? mb_substr($ssid, 0, 64) : null,
            'boot_reason' => is_string($boot) && isset(Device::BOOT_REASONS[$boot]) ? $boot : null,
            'booted_at' => is_int($uptime) && $uptime >= 0 ? now()->subSeconds($uptime) : null,
        ], fn ($v) => $v !== null));
        if ($device->outage_cause === 'pending') {
            $device->outage_cause = is_int($uptime) && $device->boot_reason !== null ? DeviceIngest::causeFromBoot($device) : 'unknown';
        }
        $device->forceFill(array_filter([
            'mac_address' => $macTaken ? null : $info['mac'],
            'firmware_version' => $info['fw'],
            'hardware' => self::hardware($info),
            'hardware_at' => now(),
            'applied_config_version' => $info['cfg'],
        ], fn ($v) => $v !== null))->save();

        if ($info['cfg'] !== $device->config_version) {
            $this->publishConfig($device);
        }
        LiveFeed::notify($device, 'status');
    }

    // The device logged in with its own account: the adoption is complete.
    public function confirmOnline(Device $device): void
    {
        if ($device->adoption_claim === null) {
            return;
        }
        $claim = $device->adoption_claim;
        $this->broker->publish($this->replyTopic($claim), '', retain: true);
        $device->forceFill(['adoption_claim' => null])->save();
        PendingDevice::query()->where('claim', $claim)->delete();
    }

    /**
     * Adopts a waiting board, as a new device or onto an existing record
     * (a replaced board keeps the history). Creates the broker login, sends
     * the sensor setup and then the login to the board.
     *
     * @param  callable(Device): void  $configure  fills the device and its channels (inside the transaction)
     */
    public function adopt(PendingDevice $pending, Device $device, callable $configure): Device
    {
        if (! $this->broker->isConfigured()) {
            throw new RuntimeException('Akun MQTT website belum diatur (MQTT_USERNAME / MQTT_PASSWORD).');
        }

        $token = bin2hex(random_bytes(32));

        DB::transaction(function () use ($pending, $device, $configure, $token) {
            // Another record that still holds this board's MAC lets go of it.
            Device::query()->where('mac_address', $pending->mac_address)->whereKeyNot($device->getKey() ?? 0)
                ->update(['mac_address' => null]);
            // Registered again: an earlier cancellation no longer applies.
            RegistrationCancellation::query()->where('mac_address', $pending->mac_address)->delete();

            $configure($device);
            $device->forceFill([
                'api_token_hash' => hash('sha256', $token),
                'mac_address' => $pending->mac_address,
                'adopted_at' => now(),
                'release_pending' => false,
                'adoption_claim' => $pending->claim,
                'firmware_version' => $pending->firmware_version,
                'hardware' => $pending->hardware,
                'hardware_at' => $pending->last_seen_at,
                'config_version' => $device->config_version + 1,
                'connection_status' => null,
            ])->save();

            // Broker first: if it fails, nothing is saved and nothing is sent.
            $this->broker->syncDevice($device, $token);
        });

        $device->load('channels');
        $prefix = config('mqtt.topic_prefix');
        // A "reset" left over from an earlier release must not hit the new login.
        $this->broker->publish("{$prefix}/{$device->identifier}/cmd", '', retain: true);
        $this->publishConfig($device);
        $this->broker->publish($this->replyTopic($pending->claim), json_encode(['id' => $device->identifier, 'token' => $token]), retain: true);
        // The claim stays on the device until it logs in (see confirmOnline).
        $pending->delete();

        LiveFeed::notifyLobby('event');

        return $device;
    }

    /**
     * Registers a waiting board as a new device with the device form's data
     * (DeviceSetup::validate): "Daftarkan" and "Pasang & daftarkan" both
     * come through here. The technical ID is made here; admins only name it.
     *
     * @param  array<string, mixed>  $data
     */
    public function adoptNew(PendingDevice $pending, array $data, bool $enabled = true): Device
    {
        $device = new Device(['identifier' => Device::newIdentifier()]);

        return $this->adopt($pending, $device, function (Device $d) use ($data, $enabled) {
            DeviceSetup::apply($d, $data, $enabled);
            // Must show a valid sensor value soon (App\Services\RegistrationProbation).
            // A disabled device is not listened to, so it could never pass.
            $d->forceFill(['probation_started_at' => $enabled ? now() : null, 'probation_until' => null]);
        });
    }

    /**
     * Puts a waiting board on an existing entry: its own one after its login
     * was wiped (Pasang ulang, factory reset), or that of the board it
     * replaces. Only the login is new; name, history, sensors, limits and
     * SIMS account stay.
     */
    public function reconnect(PendingDevice $pending, Device $device): Device
    {
        return $this->adopt($pending, $device, fn (Device $d) => null);
    }

    // "Lepas perangkat": the board forgets its login and returns to the lobby.
    // The reset is retained, so an offline board gets it when it comes back.
    // Its broker login is removed once it shows up in the lobby again.
    public function release(Device $device): void
    {
        $prefix = config('mqtt.topic_prefix');
        $this->broker->publish("{$prefix}/{$device->identifier}/cmd", json_encode(['cmd' => 'reset']), retain: true);
        $device->forceFill([
            'adopted_at' => null,
            'release_pending' => true,
            'connection_status' => 'offline',
            'probation_started_at' => null,
            'probation_until' => null,
        ])->save();
        LiveFeed::notify($device, 'event');
    }

    // "Hapus": removes the device for good, as if the board had never been
    // registered: the record with all its history (readings, events and
    // summaries go with it through the foreign keys), its broker login and
    // role, every retained message the broker keeps for it, and waiting
    // lobby entries of the same board. Broker first: if the broker cannot be
    // reached nothing is deleted, so no login is left behind.
    //
    // An online board gets a "reset" first and a moment to act on it: it
    // forgets its login and comes back as a new board in "Perangkat baru
    // menunggu". An offline board (firmware 2.4.1) does the same by itself
    // once the broker keeps refusing its deleted login; older firmware needs
    // "Pasang ulang" on the USB page or BOOT held 10 s.
    public function delete(Device $device): void
    {
        if ($this->broker->isConfigured()) {
            $prefix = config('mqtt.topic_prefix');
            $this->broker->publish("{$prefix}/{$device->identifier}/cmd", json_encode(['cmd' => 'reset']));
            // Deleting the login kicks the board off at once, which could
            // drop the reset on its way out.
            $grace = (int) config('mqtt.delete_grace_ms', 0);
            if ($grace > 0 && $device->connection_status === 'online') {
                usleep($grace * 1000);
            }
            $this->broker->deleteDevice($device);
            // After the login is gone, so an "offline" the board or its Last
            // Will published on the way out is cleared too.
            foreach (self::RETAINED_TOPICS as $topic) {
                $this->broker->publish("{$prefix}/{$device->identifier}/{$topic}", '', retain: true);
            }
            if ($device->adoption_claim !== null) {
                $this->broker->publish($this->replyTopic($device->adoption_claim), '', retain: true);
            }
        }

        DB::transaction(function () use ($device) {
            if ($device->adoption_claim !== null) {
                PendingDevice::query()->where('claim', $device->adoption_claim)->delete();
            }
            // Old lobby entries of this board would otherwise be offered for
            // registration again; the board announces itself anew anyway.
            if ($device->mac_address !== null) {
                PendingDevice::query()->where('mac_address', $device->mac_address)->delete();
            }
            $device->delete();
        });
        LiveFeed::notifyLobby('event');
    }

    private function finishRelease(Device $device): void
    {
        try {
            $prefix = config('mqtt.topic_prefix');
            // Clear everything the broker still keeps for this device, so a
            // restarted listener does not read an old "online" back in.
            foreach (self::RETAINED_TOPICS as $topic) {
                $this->broker->publish("{$prefix}/{$device->identifier}/{$topic}", '', retain: true);
            }
            $this->broker->deleteDevice($device);
            $device->forceFill(['release_pending' => false])->save();
        } catch (Throwable $e) {
            Log::error("Finishing release of {$device->identifier} failed: ".$e->getMessage());
        }
    }

    // Sends the sensor setup (retained). Safe to call any time.
    public function publishConfig(Device $device): void
    {
        if (! $device->isAdopted() || ! $this->broker->isConfigured()) {
            return;
        }
        $prefix = config('mqtt.topic_prefix');
        $this->broker->publish("{$prefix}/{$device->identifier}/config", json_encode($device->sensorConfig()), retain: true);
    }

    // Boards that stopped announcing (switched off, adopted elsewhere).
    public function prune(): int
    {
        RegistrationCancellation::query()
            ->where('cancelled_at', '<', now()->subHours(RegistrationCancellation::KEEP_HOURS))
            ->delete();

        return PendingDevice::query()
            ->where('last_seen_at', '<', now()->subHours(PendingDevice::FORGET_AFTER_HOURS))
            ->delete();
    }

    private function replyTopic(string $claim): string
    {
        return config('mqtt.lobby_prefix')."/reply/{$claim}";
    }
}
