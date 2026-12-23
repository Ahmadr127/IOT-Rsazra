<?php

namespace App\Services\Usb;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\UsbAgent;
use App\Models\UsbInstallIntent;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\HostWifi;
use App\Services\ListenerHealth;
use App\Services\RegistrationProbation;
use App\Services\Settings;
use App\Support\BoardDiagnosis;
use App\Support\DeviceSetup;
use App\Support\SensorDetection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

// "Pasang & daftarkan": one click on a USB port flashes the board and, once
// that very board shows up in the lobby, registers it under the typed name.
//
//   click ──▶ intent (agent + port + name), install command to the agent
//   agent job done ──▶ intent bound to the MAC + lobby code the board told
//                      the agent over USB right after flashing   [flashing → waiting]
//   lobby hello with that MAC + code, first seen after the click  [→ detecting]
//   first hello that reports sensors, or SETTLE_SECONDS later ──▶ registered
//   through DeviceAdoption::adoptNew, with the sensor rows the Pendaftaran
//   form would start with                                         [→ registered]
//
// advance() runs inside mqtt:listen (on every agent report, every lobby hello
// and every few seconds), so it does not depend on a browser tab. A lobby
// entry that does not match an open intent is never registered here.
//
// An admin's browser can flash the board itself (Web Serial). Then there is no
// agent and no COM port: startInBrowser() makes the intent, the page reports
// flashedInBrowser() or failedInBrowser(), and the rest is the same. While the
// board looks for the server the page reads its log and reports how far it got
// (diagnosed()), so a failure names what went wrong.
class UsbInstalls
{
    /** Whole click, from flashing to registered. */
    public const EXPIRE_MINUTES = 15;

    /** Download (60 s) + esptool (300 s at most) + settings over USB. */
    public const FLASH_SECONDS = 420;

    /** After flashing: time for the board to join Wi-Fi and reach the broker. */
    public const LOBBY_SECONDS = 90;

    /** After the board shows up: the longest wait for its first sensor report (one every 30 s). */
    public const SETTLE_SECONDS = 35;

    /** Finished clicks stay visible in their row this long. */
    public const SHOW_MINUTES = 60;

    /**
     * The website registers the board by itself in these states, so the row
     * hides Daftarkan / Pasang / Kirim setting (each would race or cancel it).
     * A failed or expired click brings them back for manual registration.
     */
    public const AUTO = ['flashing', 'waiting', 'detecting', 'registering'];

    public const STEPS = [
        'flash' => 'Menulis firmware',
        'wifi' => 'Tersambung Wi-Fi',
        'server' => 'Tersambung server',
        'detect' => 'Mendeteksi sensor',
        'register' => 'Terdaftar',
    ];

    public function __construct(
        private UsbAgents $agents,
        private DeviceAdoption $adoption,
        private Settings $settings,
    ) {}

    /**
     * The admin's click: remember it, then send the install command. Any
     * earlier click on the same port is dropped, so one board never has two.
     */
    public function start(UsbAgent $agent, string $port, string $name, string $location, ?User $user, bool $erase): UsbInstallIntent
    {
        $state = $agent->port($port);
        if (! $state) {
            throw new RuntimeException("Port {$port} tidak ada di agent ini.");
        }
        $info = $this->agents->describe($state, $agent);
        if ($info['kind'] === 'adopted') {
            // Overwriting a registered board ends its device: that needs Pasang ulang and its question.
            throw new RuntimeException("Papan di {$port} sudah terdaftar sebagai {$info['device']->name}. Pakai Pasang ulang bila memang ingin menggantinya.");
        }
        // A known board goes back to its own entry, whatever name was typed.
        if ($known = $this->knownDevice($state['hello'] ?? null)) {
            return $this->launch($agent, $state, $known->name, $known->location, $user, $erase, $info['force'], $known);
        }
        // The click on this same port is replaced below, so it does not count.
        $name = trim($name);
        $this->ensureNameFree($name, UsbInstallIntent::query()->where('usb_agent_id', $agent->id)->where('port', $port));

        return $this->launch($agent, $state, $name, $location, $user, $erase, $info['force']);
    }

    /**
     * "Pasang ulang" on a board that already has an entry: flash it, then put
     * it back on that entry (same name, history, limits and SIMS account).
     */
    public function reinstall(UsbAgent $agent, string $port, Device $device, ?User $user, bool $erase): UsbInstallIntent
    {
        $state = $agent->port($port);
        if (! $state) {
            throw new RuntimeException("Port {$port} tidak ada di agent ini.");
        }

        return $this->launch($agent, $state, $device->name, $device->location, $user, $erase, $this->agents->describe($state, $agent)['force'], $device);
    }

    /**
     * The entry of the board that gave this answer over USB, if it has one.
     *
     * @param  array<string, mixed>|null  $hello
     */
    public function knownDevice(?array $hello): ?Device
    {
        return Device::forBoard($hello['mac'] ?? null, ($hello['adopted'] ?? false) ? ($hello['device_id'] ?? null) : null);
    }

    /** What Pasang ulang asks first; same texts as in resources/js/usb-browser/panel.js. */
    public function reinstallQuestion(?array $hello): string
    {
        return $this->knownDevice($hello)
            ? 'Pasang ulang papan ini? Firmware ditulis ulang, lalu papan otomatis tersambung lagi ke perangkat yang sama. Nama, riwayat, batas alarm dan SIMS tetap.'
            : 'Perangkat ini sekarang memakai papan lain. Pasang ulang menghapus login papan ini; papan harus didaftarkan lagi. Lanjut?';
    }

    /**
     * @param  array<string, mixed>  $state  the port as the agent reported it
     * @param  ?Device  $device  the entry the board goes back to; null = a new one
     */
    private function launch(UsbAgent $agent, array $state, string $name, ?string $location, ?User $user, bool $erase, bool $force, ?Device $device = null): UsbInstallIntent
    {
        $port = $state['port'];
        $this->cancel($agent, $port);
        $intent = UsbInstallIntent::query()->create([
            'usb_agent_id' => $agent->id,
            'port' => $port,
            'name' => $name,
            'location' => $location,
            'user_id' => $user?->id,
            'status' => 'flashing',
            // A chip's MAC never changes: known now if the board answered
            // before. The lobby code is new after flashing (NVS is wiped).
            'mac_address' => $state['hello']['mac'] ?? null,
            'device_id' => $device?->id,
            'expires_at' => now()->addMinutes(self::EXPIRE_MINUTES),
        ]);
        try {
            $this->agents->send($agent, $port, 'install', $erase, $force);
        } catch (Throwable $e) {
            $intent->delete();
            throw $e;
        }

        return $intent;
    }

    /**
     * Names are unique: a device may have it, or another board still on its way to registering.
     *
     * @param  ?Builder<UsbInstallIntent>  $replaced  clicks the new one replaces; they do not count
     */
    private function ensureNameFree(string $name, ?Builder $replaced = null): void
    {
        $busy = UsbInstallIntent::query()
            ->whereIn('status', self::AUTO)
            ->whereRaw('lower(btrim(name)) = ?', [DeviceSetup::nameKey($name)])
            ->when($replaced, fn ($q) => $q->whereNotIn('id', $replaced->select('id')))
            ->first();
        if (DeviceSetup::deviceWithName($name) || $busy) {
            throw new RuntimeException(str_replace(':name', $name, DeviceSetup::NAME_TAKEN_MESSAGE)
                .($busy ? ' (sedang dipasang '.($busy->isFromBrowser() ? 'dari browser' : "di {$busy->port}").')' : ''));
        }
    }

    /**
     * "Pasang & daftarkan" flashed by the admin's own browser: only remembers
     * the click, the page does the flashing. A page that was closed halfway
     * never reported back, so the same admin trying the name again, or the
     * same board coming back, replaces the older click.
     *
     * @param  ?string  $mac  the board's, when known before flashing
     * @param  ?Device  $device  the entry the board goes back to ("Pasang ulang"); null = a new one
     */
    public function startInBrowser(string $name, ?string $location, User $user, ?string $mac, ?Device $device = null): UsbInstallIntent
    {
        $browser = UsbAgent::browser();
        $name = trim($name);
        $replaced = fn () => UsbInstallIntent::query()->open()->where('usb_agent_id', $browser->id)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', 'flashing')->where('user_id', $user->id)
                    ->whereRaw('lower(btrim(name)) = ?', [DeviceSetup::nameKey($name)]))
                ->when($mac, fn ($q) => $q->orWhere('mac_address', $mac)));
        if (! $device) {
            $this->ensureNameFree($name, $replaced());
        }
        $replaced()->delete();

        return UsbInstallIntent::query()->create([
            'usb_agent_id' => $browser->id,
            // Browsers do not tell the page which COM port it is.
            'port' => 'web-'.Str::lower(Str::random(12)),
            'name' => $name,
            'location' => $location === null ? null : trim($location),
            'user_id' => $user->id,
            'status' => 'flashing',
            'mac_address' => $mac,
            'device_id' => $device?->id,
            'expires_at' => now()->addMinutes(self::EXPIRE_MINUTES),
        ]);
    }

    /**
     * The page wrote the firmware and the settings. $mac was read from the chip
     * itself, $hello is the board's answer to the settings (with its new lobby
     * code). False when the click is not waiting for this any more (timed out).
     *
     * @param  array<string, mixed>|null  $hello
     */
    public function flashedInBrowser(UsbInstallIntent $intent, string $mac, ?array $hello): bool
    {
        $mac = strtoupper($mac);
        // Taken once, and never after the listener gave up on it.
        $taken = UsbInstallIntent::query()->whereKey($intent->id)->where('status', 'flashing')->update([
            'status' => 'waiting',
            'mac_address' => $mac,
            'code' => ($hello['mac'] ?? null) === $mac ? ($hello['code'] ?? null) : null,
            'flashed_at' => now(),
            'updated_at' => now(),
        ]) === 1;
        if ($taken) {
            // One board never has two clicks: an older one would race this one.
            UsbInstallIntent::query()->open()->where('mac_address', $mac)->whereKeyNot($intent->id)->delete();
        }
        $intent->refresh();

        return $taken;
    }

    /** The page could not flash the board (or was closed while flashing). */
    public function failedInBrowser(UsbInstallIntent $intent, string $message): void
    {
        if ($intent->status === 'flashing') {
            $this->fail($intent, 'flash', 'failed', $message);
        }
    }

    /** How far the board got, from its own log. Only for the texts: it decides nothing. */
    public function diagnosed(UsbInstallIntent $intent, BoardDiagnosis $diagnosis): void
    {
        Cache::put("usb-install-diagnosis.{$intent->id}", $diagnosis->toArray(), now()->addMinutes(self::EXPIRE_MINUTES));
    }

    private function diagnosis(UsbInstallIntent $intent): ?BoardDiagnosis
    {
        $data = $intent->isFromBrowser() ? Cache::get("usb-install-diagnosis.{$intent->id}") : null;

        return $data ? new BoardDiagnosis(...$data) : null;
    }

    /** A new click on the port (Pasang, Kirim setting, Pasang & daftarkan) replaces an open one. */
    public function cancel(UsbAgent $agent, string $port): void
    {
        UsbInstallIntent::query()->open()->where('usb_agent_id', $agent->id)->where('port', $port)->delete();
    }

    /** Moves every open click forward. Safe to call any time, as often as wanted. */
    public function advance(): void
    {
        $intents = UsbInstallIntent::query()->open()->with('agent')->orderBy('id')->get();
        foreach ($intents as $intent) {
            try {
                match ($intent->status) {
                    'flashing' => $this->advanceFlashing($intent),
                    'waiting' => $this->advanceWaiting($intent),
                    'detecting' => $this->advanceDetecting($intent),
                    'checking' => $this->advanceChecking($intent),
                };
                // Registered already: the probation decides from here, not the clock of the click.
                if ($intent->isOpen() && $intent->status !== 'checking' && now()->gte($intent->expires_at)) {
                    $this->fail($intent, $this->currentStep($intent), 'expired',
                        'Waktu habis ('.self::EXPIRE_MINUTES.' menit). Papan tidak didaftarkan otomatis; klik Pasang & daftarkan lagi atau daftarkan manual.');
                }
            } catch (Throwable $e) {
                Log::error("Pasang & daftarkan #{$intent->id} ({$intent->port}): ".$e->getMessage());
            }
        }
        UsbInstallIntent::query()->where('created_at', '<', now()->subDay())->delete();
    }

    private function advanceFlashing(UsbInstallIntent $intent): void
    {
        if ($intent->isFromBrowser()) {
            // Nobody reports here: the page itself says when it is done (flashedInBrowser).
            if ($intent->created_at->lte(now()->subSeconds(self::FLASH_SECONDS))) {
                $this->fail($intent, 'flash', 'failed', 'Browser tidak memberi kabar: halaman Pasang via USB ditutup saat memasang? Hubungkan papan lagi, lalu ulangi.');
            }

            return;
        }
        $agent = $intent->agent;
        $port = $agent?->port($intent->port);
        if (! $agent || ! $agent->online) {
            $this->fail($intent, 'flash', 'failed', 'Agent USB offline (php artisan usb:watch berhenti?).');

            return;
        }
        if (! $port) {
            $this->fail($intent, 'flash', 'failed', "Papan dicabut dari {$intent->port}.");

            return;
        }
        $job = $port['job'] ?? null;
        // Only a job the agent reported after the click belongs to it.
        $ours = $job && ($job['kind'] ?? null) === 'install'
            && (int) ($job['seen_at'] ?? 0) >= $intent->created_at->getTimestamp();
        $age = now()->getTimestamp() - $intent->created_at->getTimestamp();

        if (! $ours) {
            if ($age >= UsbAgents::ACK_SECONDS) {
                $this->fail($intent, 'flash', 'failed', 'Agent tidak menanggapi perintah pasang ('.$age.' detik). Pastikan php artisan usb:watch berjalan, lalu klik lagi.');
            }

            return;
        }
        if (($job['ok'] ?? null) === false) {
            $this->fail($intent, 'flash', 'failed', 'Gagal memasang firmware: '.($job['message'] ?? 'tanpa keterangan dari agent'));

            return;
        }
        if (($job['ok'] ?? null) !== true) {
            $silent = now()->getTimestamp() - (int) $job['seen_at'];
            if ($silent >= UsbAgents::STALL_SECONDS || $age >= self::FLASH_SECONDS) {
                $this->fail($intent, 'flash', 'failed', 'Macet: tidak ada kabar dari agent ('.($job['message'] ?? '').').');
            }

            return;
        }

        // Done: the board restarted with the new settings and told the agent
        // who it is now.
        $hello = $port['hello'] ?? null;
        $mac = $hello['mac'] ?? $intent->mac_address;
        if (! $mac) {
            $this->fail($intent, 'flash', 'failed', 'Firmware terpasang, tapi papan tidak menjawab lewat USB setelah restart, jadi papan ini tidak bisa dikenali. Daftarkan manual dari Perangkat baru menunggu.');

            return;
        }
        $intent->forceFill([
            'status' => 'waiting',
            'mac_address' => strtoupper($mac),
            'code' => isset($hello['code']) && ($hello['mac'] ?? null) ? strtoupper($hello['code']) : null,
            'flashed_at' => now(),
        ])->save();
        $this->advanceWaiting($intent);
    }

    private function advanceWaiting(UsbInstallIntent $intent): void
    {
        $pending = $this->matchingLobbyEntry($intent);
        if ($pending) {
            $intent->forceFill(['status' => 'detecting', 'claim' => $pending->claim, 'code' => $pending->code, 'lobby_seen_at' => now()])->save();
            $this->advanceDetecting($intent);

            return;
        }
        // Registered by hand ("Daftarkan") before this check saw the lobby entry.
        if ($device = $this->registeredSinceClick($intent)) {
            $this->finish($intent, $device, 'Sudah didaftarkan manual.');

            return;
        }
        // Registered before but never logged in: the lobby hands such a board
        // its login again by itself (DeviceAdoption::recordHello), so it is
        // not listed there and is simply online.
        $device = Device::forBoard($intent->mac_address);
        if ($device?->connection_status === 'online' && $device->last_seen_at?->gt($intent->flashed_at)) {
            $this->finish($intent, $device, 'Tersambung kembali sebagai "'.$device->name.'".');

            return;
        }
        if ($intent->flashed_at->lt(now()->subSeconds(self::LOBBY_SECONDS))) {
            $diagnosis = $this->diagnosis($intent);
            $this->fail($intent, $diagnosis?->step() ?? 'wifi', 'failed', $diagnosis?->message() ?? $this->notInLobbyMessage());
        }
    }

    /**
     * The lobby entry of exactly this board: same MAC, the lobby code it told
     * the agent after flashing (when it did), and first seen after the click
     * (flashing wipes the old claim, so an older entry is another life of the
     * board). Entries the admin chose to ignore are left alone.
     */
    public function matchingLobbyEntry(UsbInstallIntent $intent): ?PendingDevice
    {
        if (! $intent->mac_address) {
            return null;
        }

        return PendingDevice::query()
            ->where('mac_address', $intent->mac_address)
            ->when($intent->code, fn ($q) => $q->where('code', $intent->code))
            ->where('ignored', false)
            ->where('first_seen_at', '>=', $intent->created_at)
            ->orderByDesc('last_seen_at')
            ->first();
    }

    private function advanceDetecting(UsbInstallIntent $intent): void
    {
        $pending = PendingDevice::query()->where('claim', $intent->claim)->first();
        if (! $pending) {
            // Registered by hand meanwhile ("Daftarkan"), or the board was reset.
            $device = $this->registeredSinceClick($intent);
            $device
                ? $this->finish($intent, $device, 'Sudah didaftarkan manual.')
                : $this->fail($intent, 'register', 'failed', 'Papan hilang dari Perangkat baru menunggu sebelum didaftarkan.');

            return;
        }
        if ($pending->ignored) {
            $this->fail($intent, 'register', 'failed', 'Papan diabaikan di Perangkat baru menunggu; tidak didaftarkan.');

            return;
        }
        $detection = SensorDetection::fromHardware($pending->hardware);
        $settled = ! $detection->isEmpty() || $intent->lobby_seen_at->lte(now()->subSeconds(self::SETTLE_SECONDS));
        if (! $settled) {
            return;
        }
        // The same board never gets a second entry: a known one goes back to its own.
        $known = $intent->device ?? $pending->previousDevice();
        // Never registered without a sensor. Analog/digital sensors cannot be
        // detected: those boards are registered by hand with the sensors added.
        // A known board has its sensors set up already.
        if (! $known && $detection->isEmpty()) {
            $this->fail($intent, 'register', 'failed', DeviceSetup::NO_SENSOR_MESSAGE
                .' Papan tidak menemukan sensor dalam '.self::SETTLE_SECONDS.' detik, jadi tidak didaftarkan. Papan tetap di Perangkat baru menunggu: untuk sensor analog/digital, klik Daftarkan di sana dan tambahkan sensornya.');

            return;
        }
        // Taken once: a second advance() running at the same time skips it.
        $claimed = UsbInstallIntent::query()->whereKey($intent->id)->where('status', 'detecting')->update(['status' => 'registering']);
        if ($claimed !== 1) {
            return;
        }
        $intent->status = 'registering';

        try {
            $device = $known
                ? $this->adoption->reconnect($pending, $known)
                : $this->register($pending, $intent->name, $intent->location);
        } catch (ValidationException $e) {
            $this->fail($intent, 'register', 'failed', 'Pendaftaran gagal: '.collect($e->errors())->flatten()->first());

            return;
        } catch (Throwable $e) {
            report($e);
            $this->fail($intent, 'register', 'failed', 'Pendaftaran gagal, tidak ada yang disimpan: '.$e->getMessage());

            return;
        }
        $this->finish($intent, $device, $known
            ? $this->reconnectedMessage($intent, $device)
            : 'Sensor: '.$detection->summary().'.');
    }

    private function reconnectedMessage(UsbInstallIntent $intent, Device $device): string
    {
        $message = 'Papan ini sudah dikenal, jadi disambungkan kembali ke "'.$device->name.'". Riwayat dan pengaturannya tetap.';
        if (DeviceSetup::nameKey($intent->name) !== DeviceSetup::nameKey($device->name)) {
            $message .= ' Nama "'.$intent->name.'" tidak dipakai; ganti nama lewat Ubah.';
        }
        if (DeviceSetup::sensorsDiffer($device)) {
            $message .= ' Sensor di papan berbeda dari pengaturannya: periksa lewat Ubah.';
        }
        if (! $device->is_enabled) {
            $message .= ' Perangkat ini masih nonaktif: aktifkan agar bisa mengirim data.';
        }

        return $message;
    }

    /** Registered, on probation: done once a sensor sends a valid value (RegistrationProbation). */
    private function advanceChecking(UsbInstallIntent $intent): void
    {
        $device = $intent->device_id ? Device::query()->find($intent->device_id) : null;
        if (! $device) {
            // A cancelled probation marks the click itself; this is a delete by hand.
            $this->fail($intent, 'register', 'failed', 'Perangkat sudah dihapus sebelum sensornya terbaca.');

            return;
        }
        if (! $device->onProbation()) {
            $intent->forceFill(['status' => 'registered', 'finished_at' => now()])->save();
        }
    }

    private function registeredSinceClick(UsbInstallIntent $intent): ?Device
    {
        return $intent->mac_address === null ? null
            : Device::query()->where('mac_address', $intent->mac_address)->where('adopted_at', '>=', $intent->created_at)->first();
    }

    /**
     * The Pendaftaran form as an admin would send it without changing
     * anything: the typed name and location, the sensor rows detection fills in, starting
     * timers and the types' default alarm limits. Same validation, same path.
     */
    public function register(PendingDevice $pending, string $name, ?string $location): Device
    {
        $form = DeviceSetup::detectedFormValues(new Device, SensorDetection::fromHardware($pending->hardware));
        $request = Request::create('/', 'POST', [
            'name' => $name,
            // A click made before Lokasi was asked has none: validation then fails
            // this step, and the board waits in the lobby for Daftarkan by hand.
            'location' => $location ?? '',
            'is_enabled' => '1',
            'interval_seconds' => $form['interval_seconds'],
            'onewire_pin' => $form['onewire_pin'],
            'confirm_seconds' => $form['confirm_seconds'],
            'clear_seconds' => $form['clear_seconds'],
            'online_timeout_seconds' => $form['online_timeout_seconds'],
            'channels' => array_map(fn (array $row) => array_diff_key($row, ['reading' => true]), $form['channels']),
        ]);
        $data = DeviceSetup::validate($request, $pending->firmware_version);

        return $this->adoption->adoptNew($pending, $data);
    }

    private function finish(UsbInstallIntent $intent, Device $device, string $message): void
    {
        $checking = $device->onProbation();
        $intent->forceFill([
            'status' => $checking ? 'checking' : 'registered', 'device_id' => $device->id, 'message' => $message,
            'finished_at' => $checking ? null : now(),
        ])->save();
    }

    private function fail(UsbInstallIntent $intent, string $step, string $status, string $message): void
    {
        $intent->forceFill(['status' => $status, 'failed_step' => $step, 'message' => $message, 'finished_at' => now()])->save();
    }

    private function currentStep(UsbInstallIntent $intent): string
    {
        return match ($intent->status) {
            'flashing' => 'flash',
            'waiting' => 'wifi',
            default => 'detect',
        };
    }

    /** Why a freshly flashed board did not show up, without its log: Wi-Fi and server cannot be told apart from here. */
    public function notInLobbyMessage(): string
    {
        $ssid = (string) $this->settings->get('new_device_wifi_ssid');
        $host = trim($this->settings->get('broker_host').':'.$this->settings->get('broker_port'), ':');
        $message = 'Papan tidak muncul di server dalam '.self::LOBBY_SECONDS.' detik: papan tidak bisa masuk Wi-Fi "'.$ssid
            .'" atau tidak menjangkau server '.$host.'. Pastikan Wi-Fi/hotspot itu menyala dan laptop server tersambung ke jaringan yang sama';
        $hostSsid = app(HostWifi::class)->currentSsid();
        if ($hostSsid !== null && $hostSsid !== $ssid) {
            $message .= ' (laptop server sekarang di Wi-Fi "'.$hostSsid.'")';
        }

        return $message.'.';
    }

    public function isAutoRegistering(?UsbInstallIntent $intent): bool
    {
        return $intent !== null && in_array($intent->status, self::AUTO, true);
    }

    /**
     * Lobby entries a running Pasang & daftarkan is about to register, for the
     * "Perangkat baru menunggu" list. Same match as matchingLobbyEntry().
     *
     * @param  \Illuminate\Support\Collection<int, PendingDevice>  $pending
     * @return list<int>
     */
    public function autoRegisteringPendingIds(\Illuminate\Support\Collection $pending): array
    {
        $intents = UsbInstallIntent::query()->whereIn('status', ['waiting', 'detecting', 'registering'])
            ->whereNotNull('mac_address')->get();
        if ($intents->isEmpty()) {
            return [];
        }

        return $pending->filter(fn (PendingDevice $p) => $intents->contains(fn (UsbInstallIntent $i) => ($i->claim && $i->claim === $p->claim)
            || (strcasecmp($i->mac_address, (string) $p->mac_address) === 0
                && (! $i->code || strcasecmp($i->code, (string) $p->code) === 0)
                && $p->first_seen_at?->gte($i->created_at))))
            ->pluck('id')->values()->all();
    }

    /** Latest click per port of an agent, open or recently finished. @return array<string, UsbInstallIntent> */
    public function forAgent(UsbAgent $agent): array
    {
        return UsbInstallIntent::query()
            ->where('usb_agent_id', $agent->id)
            ->where('created_at', '>=', now()->subMinutes(self::SHOW_MINUTES))
            ->with('device')
            ->orderBy('id')
            ->get()
            ->keyBy('port')
            ->all();
    }

    /**
     * The five steps as the row shows them.
     *
     * @return list<array{key: string, label: string, state: string, note: ?string}> state: done|active|failed|pending
     */
    public function steps(UsbInstallIntent $intent, ?array $port = null): array
    {
        $order = array_keys(self::STEPS);
        $listenerDown = ListenerHealth::isDown();
        $states = array_fill_keys($order, 'pending');
        $notes = array_fill_keys($order, null);

        $diagnosis = $intent->status === 'waiting' ? $this->diagnosis($intent) : null;
        $reached = match ($intent->status) {
            'flashing' => 'flash',
            'waiting' => $diagnosis?->step() ?? 'wifi',
            'detecting', 'registering' => 'detect',
            'checking' => 'register',
            'registered' => null,
            default => $intent->failed_step ?? 'flash',
        };
        foreach ($order as $key) {
            if ($key === $reached) {
                break;
            }
            $states[$key] = 'done';
        }

        if ($intent->status === 'registered') {
            $notes['register'] = $intent->message;
        } elseif (in_array($intent->status, ['failed', 'expired'], true)) {
            $states[$reached] = 'failed';
            $notes[$reached] = $intent->message;
        } else {
            $states[$reached] = 'active';
            if ($reached === 'flash') {
                $job = $port['job'] ?? null;
                $notes['flash'] = $job && (int) ($job['seen_at'] ?? 0) >= $intent->created_at->getTimestamp()
                    ? trim(($job['message'] ?? '').(($job['step'] ?? '') === 'flash' ? ' '.number_format((float) ($job['progress'] ?? 0), 0).'%' : ''))
                    : ($intent->isFromBrowser() ? 'Sedang ditulis dari browser...' : 'Menunggu agent...');
            }
            if ($diagnosis) {
                $notes[$reached] = $diagnosis->progress();
            } elseif ($reached === 'wifi') {
                // Wi-Fi and server can only be seen together: the board shows
                // up in the lobby once it has both.
                $states['server'] = 'active';
                $notes['wifi'] = 'Menunggu papan masuk Wi-Fi "'.$this->settings->get('new_device_wifi_ssid').'" dan muncul di server...';
            }
            if ($reached === 'detect') {
                $notes['detect'] = 'Menunggu laporan sensor dari papan (paling lama '.self::SETTLE_SECONDS.' detik)...';
            }
            if ($reached === 'register') {
                $notes['register'] = 'Terdaftar, menunggu sensor terbaca stabil ('.$intent->message.'). Bila dalam '
                    .RegistrationProbation::seconds().' detik setelah papan tersambung tidak ada sensor yang terbaca stabil '
                    .RegistrationProbation::STEADY_SECONDS.' detik, pendaftaran dibatalkan otomatis.';
            }
            // Only mqtt:listen moves a click past the agent's report and
            // registers the board: an old listener process never will.
            if (ListenerHealth::isOutdated()) {
                $states[$reached] = 'failed';
                $notes[$reached] = 'mqtt:listen masih menjalankan kode lama, jadi papan tidak akan didaftarkan otomatis. Hentikan dengan Ctrl+C lalu jalankan lagi php artisan mqtt:listen; langkah ini lanjut sendiri.';
            }
            // Nothing moves while mqtt:listen is down; say so instead of waiting forever.
            elseif ($listenerDown && $reached !== 'flash') {
                $failed = $reached === 'wifi' ? 'server' : $reached;
                $states[$failed] = 'failed';
                $notes[$failed] = 'Server/listener tidak berjalan (php artisan mqtt:listen). Jalankan lagi; langkah ini lanjut sendiri.';
            }
        }

        return array_map(fn (string $key) => [
            'key' => $key, 'label' => self::STEPS[$key], 'state' => $states[$key], 'note' => $notes[$key],
        ], $order);
    }
}
