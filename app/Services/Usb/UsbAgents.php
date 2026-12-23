<?php

namespace App\Services\Usb;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\UsbAgent;
use App\Services\Mqtt\BrokerAccounts;
use App\Services\Mqtt\LobbyLogin;
use App\Services\Settings;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

// "Pasang via USB": agents report the boards plugged into their PC, and an
// admin's click sends the agent an install (flash + settings) or a settings-
// only command.
//
//   agent ── <agents>/<id>/ports (retained snapshot) ──▶ usb_agents.ports
//   admin clicks Pasang ──▶ <agents>/<id>/cmd {"cmd":"install",...}
//   agent flashes, sends AZRA-SET over serial ──▶ board joins the lobby
//   ──▶ "Perangkat baru menunggu" (matched by MAC on the USB page).
class UsbAgents
{
    /** Port states an agent reports. */
    public const STATES = ['probing', 'azra', 'unknown', 'busy', 'working'];

    public const MAC_REGEX = '/\A[0-9A-F]{2}(:[0-9A-F]{2}){5}\z/i';

    /** A command the agent has not answered within this time is shown as failed. */
    public const ACK_SECONDS = 20;

    /** A running job without any news for this long is shown as stuck. Agents
     *  report flash progress every second and give up downloads after 60 s. */
    public const STALL_SECONDS = 120;

    public function __construct(
        private BrokerAccounts $broker,
        private Settings $settings,
        private FirmwareStore $firmware,
        private LobbyLogin $lobby,
    ) {}

    /** @return array{0: UsbAgent, 1: string} the agent and its plain token (shown once) */
    public function create(string $name): array
    {
        // The website account must be allowed to send agent commands; without
        // it the broker drops them silently (needed once per broker).
        $this->broker->ensureBackendRole();
        $token = UsbAgent::newToken();
        $agent = UsbAgent::query()->create([
            'identifier' => UsbAgent::newIdentifier(),
            'name' => $name,
            'token_hash' => hash('sha256', $token),
        ]);
        $this->broker->syncAgent($agent, $token);

        return [$agent, $token];
    }

    /**
     * The website's own agent (php artisan usb:watch): created when missing,
     * with a new token on every call (only its hash is stored, so the old one
     * cannot be read back). @return array{0: UsbAgent, 1: string}
     */
    public function ensureLocal(): array
    {
        $this->broker->ensureBackendRole();
        $token = UsbAgent::newToken();
        $agent = UsbAgent::query()->firstOrNew(['identifier' => UsbAgent::LOCAL_IDENTIFIER]);
        $agent->name = UsbAgent::LOCAL_NAME;
        $agent->token_hash = hash('sha256', $token);
        $agent->save();
        $this->broker->syncAgent($agent, $token);

        return [$agent, $token];
    }

    /** Config of the local agent: same PC as the broker and the website. @return array<string, mixed> */
    public function localConfigFile(UsbAgent $agent, string $token): array
    {
        $host = (string) config('mqtt.host');

        return [
            'agent_id' => $agent->identifier,
            'token' => $token,
            'broker_host' => in_array($host, ['', 'localhost'], true) ? '127.0.0.1' : $host,
            'broker_port' => (int) config('mqtt.port'),
            'website_url' => rtrim((string) config('usb_agent.website_url'), '/'),
            'esptool' => (string) config('usb_agent.esptool'),
        ];
    }

    public function regenerateToken(UsbAgent $agent): string
    {
        $token = UsbAgent::newToken();
        $agent->update(['token_hash' => hash('sha256', $token)]);
        $this->broker->syncAgent($agent, $token);

        return $token;
    }

    public function delete(UsbAgent $agent): void
    {
        $this->broker->deleteAgent($agent);
        $prefix = config('mqtt.agents_prefix');
        $this->broker->publish("{$prefix}/{$agent->identifier}/ports", '', true);
        $this->broker->publish("{$prefix}/{$agent->identifier}/status", '', true);
        $agent->delete();
    }

    /** Content of agent.json for the agent program. @return array<string, mixed> */
    public function configFile(UsbAgent $agent, string $token, string $websiteUrl): array
    {
        // A remote agent runs on another PC, so it needs the address boards
        // use (Pengaturan sistem), then MQTT_PUBLIC_HOST. The website's own
        // MQTT_HOST (often 127.0.0.1) is only a last resort.
        $host = trim((string) $this->settings->get('broker_host'));
        $port = (int) $this->settings->get('broker_port');
        if ($host === '') {
            $host = trim((string) config('mqtt.public_host'));
        }
        if ($host === '') {
            $host = trim((string) config('mqtt.host'));
            $port = 0;
        }

        return [
            'agent_id' => $agent->identifier,
            'token' => $token,
            'broker_host' => in_array($host, ['', 'localhost'], true) ? '127.0.0.1' : $host,
            'broker_port' => $port > 0 ? $port : (int) config('mqtt.port'),
            // The address the admin's browser used; the agent downloads the
            // firmware from it.
            'website_url' => rtrim($websiteUrl, '/'),
            'esptool' => '',
        ];
    }

    /** Download name of agent.json. The agent picks files with this name
     *  (and the old agent*.json) up from the Downloads folder by itself. */
    public function configFileName(UsbAgent $agent): string
    {
        $name = Str::limit(Str::slug($agent->name), 40, '') ?: $agent->identifier;

        return 'azra-usb-agent-'.$name.'.json';
    }

    /** What a board answers to "AZRA?" over USB. @return array<string, list<string>> */
    public static function helloRules(string $key): array
    {
        return [
            $key => ['nullable', 'array'],
            "{$key}.mac" => ['nullable', 'string', 'regex:'.self::MAC_REGEX],
            "{$key}.fw" => ['nullable', 'string', 'max:20'],
            "{$key}.adopted" => ['nullable', 'boolean'],
            "{$key}.configured" => ['nullable', 'boolean'],
            "{$key}.device_id" => ['nullable', 'string', 'max:40'],
            "{$key}.code" => ['nullable', 'string', 'max:4'],
            "{$key}.wifi_ssid" => ['nullable', 'string', 'max:32'],
        ];
    }

    /** @param array<string, mixed> $hello validated with helloRules() @return array<string, mixed> */
    public static function cleanHello(array $hello): array
    {
        return [
            'mac' => isset($hello['mac']) ? strtoupper($hello['mac']) : null,
            'fw' => $hello['fw'] ?? null,
            'adopted' => (bool) ($hello['adopted'] ?? false),
            'configured' => (bool) ($hello['configured'] ?? false),
            'device_id' => $hello['device_id'] ?? null,
            'code' => isset($hello['code']) ? strtoupper($hello['code']) : null,
            'wifi_ssid' => $hello['wifi_ssid'] ?? null,
        ];
    }

    public function recordStatus(string $identifier, string $message): void
    {
        $agent = UsbAgent::query()->where('identifier', $identifier)->first();
        if (! $agent) {
            return;
        }
        $online = trim($message) === 'online';
        $agent->online = $online;
        if ($online) {
            $agent->last_seen_at = now();
        } else {
            // Ports are unknown while the agent is away, and so is the fate
            // of commands it had not answered yet.
            foreach ($agent->portList() as $port) {
                Cache::forget($this->commandKey($agent, (string) ($port['port'] ?? '')));
            }
            $agent->ports = [];
        }
        $agent->save();
    }

    public function recordPorts(string $identifier, string $message): void
    {
        $agent = UsbAgent::query()->where('identifier', $identifier)->first();
        if (! $agent || $message === '') {
            return;
        }
        $data = json_decode($message, true);
        $validator = Validator::make(is_array($data) ? $data : [], [
            'ports' => ['present', 'array', 'max:64'],
            'ports.*.port' => ['required', 'string', 'max:32'],
            'ports.*.chip' => ['nullable', 'string', 'max:20'],
            'ports.*.vid' => ['nullable', 'string', 'max:4'],
            'ports.*.pid' => ['nullable', 'string', 'max:4'],
            'ports.*.description' => ['nullable', 'string', 'max:120'],
            'ports.*.state' => ['required', 'in:'.implode(',', self::STATES)],
            ...self::helloRules('ports.*.hello'),
            'ports.*.job' => ['nullable', 'array'],
            'ports.*.job.kind' => ['nullable', 'in:install,provision'],
            'ports.*.job.step' => ['nullable', 'string', 'max:20'],
            'ports.*.job.progress' => ['nullable', 'numeric', 'between:0,100'],
            'ports.*.job.message' => ['nullable', 'string', 'max:300'],
            'ports.*.job.ok' => ['nullable', 'boolean'],
            'ports.*.job.at' => ['nullable', 'integer'],
            'agent.version' => ['nullable', 'string', 'max:20'],
            'agent.host' => ['nullable', 'string', 'max:80'],
        ]);
        if ($validator->fails()) {
            return;
        }
        $data = $validator->validated();
        $previous = collect($agent->portList())->keyBy('port');

        $ports = collect($data['ports'])->map(function (array $p) use ($agent, $previous) {
            // seen_at = server time of the last change to the job. The agent
            // only reports when something changes, so a job whose seen_at
            // gets old is stuck (server clock: no trust in the PC's clock).
            $job = $p['job'] ?? null;
            if ($job) {
                $before = $previous->get($p['port'])['job'] ?? null;
                $seenAt = $before['seen_at'] ?? null;
                unset($before['seen_at']);
                // jsonb stores keys sorted: compare without key order.
                $same = is_array($before) && Arr::sortRecursive($before) === Arr::sortRecursive($job);
                if (! $same || $seenAt === null) {
                    $seenAt = now()->timestamp;
                    // Any change in the job means the agent took the command.
                    Cache::forget($this->commandKey($agent, $p['port']));
                }
                $job['seen_at'] = $seenAt;
            }
            if ($p['state'] === 'working') {
                Cache::forget($this->commandKey($agent, $p['port']));
            }
            $hello = $p['hello'] ?? null;
            if ($hello) {
                $hello = self::cleanHello($hello);
                // seen_at = server time this board state was first reported. The
                // agent reads the board over USB only now and then, so the state
                // can be older than a registration done later over the network.
                $beforeHello = $previous->get($p['port'])['hello'] ?? null;
                $helloSeenAt = is_array($beforeHello) ? ($beforeHello['seen_at'] ?? null) : null;
                unset($beforeHello['seen_at']);
                $hello['seen_at'] = is_array($beforeHello) && Arr::sortRecursive($beforeHello) === Arr::sortRecursive($hello) ? ($helloSeenAt ?? 0) : now()->timestamp;
            }

            return [
                'port' => $p['port'],
                'chip' => $p['chip'] ?? null,
                'description' => $p['description'] ?? null,
                'state' => $p['state'],
                'hello' => $hello,
                'job' => $job,
            ];
        })->sortBy('port', SORT_NATURAL)->values()->all();

        $agent->update([
            'ports' => $ports,
            'online' => true,
            'last_seen_at' => now(),
            'agent_version' => $data['agent']['version'] ?? $agent->agent_version,
            'host' => $data['agent']['host'] ?? $agent->host,
        ]);
    }

    /**
     * What the USB page shows for a board: what it is, and what the admin can do.
     *
     * command: the admin's last click the agent has not taken yet
     * ({kind, age, late}; late = no answer within ACK_SECONDS).
     * stalled: a running job without news for STALL_SECONDS.
     *
     * @param  array<string, mixed>  $port
     * @return array{kind: string, device: ?Device, pending: ?PendingDevice, can_install: bool, needs_confirm: bool, force: bool, command: ?array, stalled: bool, device_deleted: bool}
     */
    public function describe(array $port, ?UsbAgent $agent = null): array
    {
        $hello = $port['hello'] ?? null;
        $device = null;
        $pending = null;
        $kind = $port['state'];
        if ($hello) {
            if ($hello['adopted'] ?? false) {
                // The board says it is registered; only the website knows
                // whether that device still exists. A board that still holds
                // the login of a deleted device is not registered: it only
                // needs a fresh install to come back as a new board.
                $device = Device::query()->where('identifier', $hello['device_id'] ?? '')->first();
                $kind = $device ? 'adopted' : 'orphaned';
            } elseif ($hello['configured'] ?? false) {
                $kind = 'lobby';
                $pending = PendingDevice::query()
                    ->where('mac_address', $hello['mac'] ?? '')
                    ->where('ignored', false)
                    ->orderByDesc('last_seen_at')
                    ->first();
                // Registered over the network after this USB snapshot, whichever
                // way (Pasang & daftarkan, Daftarkan on Perangkat, the waiting
                // list): the board is registered, even if USB still says lobby.
                $registered = $this->registeredSince($hello, $pending);
                if ($registered) {
                    [$kind, $device, $pending] = ['adopted', $registered, null];
                }
            } else {
                $kind = 'unconfigured';
            }
        }
        $job = $port['job'] ?? null;
        $running = $job && ($job['ok'] ?? null) === null;
        $stalled = $running && isset($job['seen_at'])
            && now()->timestamp - (int) $job['seen_at'] >= self::STALL_SECONDS;
        $working = $port['state'] === 'working' && ! $stalled;

        $command = null;
        if ($agent && ($sent = Cache::get($this->commandKey($agent, (string) $port['port'])))) {
            $age = max(0, now()->timestamp - (int) $sent['sent_at']);
            $command = ['kind' => $sent['kind'], 'age' => $age, 'late' => $age >= self::ACK_SECONDS];
        }

        return [
            'kind' => $kind,
            'device' => $device,
            'pending' => $pending,
            // A late or stuck command may be sent again.
            'can_install' => ! $working && ! ($command && ! $command['late'])
                && in_array($port['state'], ['azra', 'unknown', 'working'], true),
            // Overwriting a registered board ends its device: ask first.
            'needs_confirm' => $kind === 'adopted',
            // The agent refuses to flash a board that reports a login
            // unless told to; nothing is lost on an orphaned one.
            'force' => in_array($kind, ['adopted', 'orphaned'], true),
            'command' => $command,
            'stalled' => $stalled,
            // The board still holds the login of a device deleted on the website.
            'device_deleted' => $kind === 'orphaned',
        ];
    }

    /**
     * The device this lobby board was registered as after the agent last read it
     * over USB. A newer lobby entry for the same board (it was reset since) wins.
     *
     * @param  array<string, mixed>  $hello
     */
    private function registeredSince(array $hello, ?PendingDevice $pending): ?Device
    {
        $mac = (string) ($hello['mac'] ?? '');
        if ($mac === '') {
            return null;
        }
        $device = Device::query()
            ->where('mac_address', $mac)
            ->whereNotNull('adopted_at')
            ->where('release_pending', false)
            ->where('adopted_at', '>=', Carbon::createFromTimestamp((int) ($hello['seen_at'] ?? 0)))
            ->first();
        if (! $device || ($pending && $pending->first_seen_at && $pending->first_seen_at->gt($device->adopted_at))) {
            return null;
        }

        return $device;
    }

    /** Settings a board needs, or an error message for the admin. @return array<string, mixed>|string */
    public function boardSettings(): array|string
    {
        $ssid = (string) $this->settings->get('new_device_wifi_ssid');
        $host = (string) $this->settings->get('broker_host');
        $lobby = (string) config('mqtt.lobby_password');
        if ($ssid === '') {
            return 'Isi dulu Wi-Fi untuk perangkat baru di Pengaturan sistem.';
        }
        if ($host === '') {
            return 'Isi dulu alamat server (broker MQTT) di Pengaturan sistem.';
        }
        if ($lobby === '') {
            return 'MQTT_LOBBY_PASSWORD belum diisi di .env server.';
        }

        return [
            'wifi_ssid' => $ssid,
            'wifi_pass' => $this->settings->newDeviceWifiPassword(),
            'mqtt_host' => $host,
            'mqtt_port' => (int) $this->settings->get('broker_port'),
            'lobby_pass' => $lobby,
        ];
    }

    // Flash + settings (install) or settings only (provision). Never sent
    // without an admin's click; the agent itself refuses to flash an adopted
    // board unless $force.
    public function send(UsbAgent $agent, string $port, string $kind, bool $erase = false, bool $force = false): void
    {
        if (! $agent->online) {
            throw new RuntimeException('Agent sedang offline.');
        }
        $state = $agent->port($port);
        if (! $state) {
            throw new RuntimeException("Port {$port} tidak ada di agent ini.");
        }
        $settings = $this->boardSettings();
        if (is_string($settings)) {
            throw new RuntimeException($settings);
        }
        // The board gets the lobby password now: make sure the broker takes it.
        $this->lobby->ensure();
        $command = ['cmd' => $kind, 'port' => $port, 'settings' => $settings];
        if ($kind === 'install') {
            $firmware = $this->firmware->current();
            if (! $firmware) {
                throw new RuntimeException('Belum ada firmware di server. Jalankan php artisan firmware:publish.');
            }
            $command += [
                'erase' => $erase,
                'force' => $force,
                'firmware' => ['version' => $firmware['version'], 'sha256' => $firmware['sha256'], 'size' => $firmware['size']],
            ];
        }
        $this->publishCommand($agent, $command);
    }

    public function probe(UsbAgent $agent, string $port): void
    {
        $this->publishCommand($agent, ['cmd' => 'probe', 'port' => $port]);
    }

    /** @param array<string, mixed> $command */
    private function publishCommand(UsbAgent $agent, array $command): void
    {
        $prefix = config('mqtt.agents_prefix');
        // Not retained: a command must not run again when the agent reconnects.
        $this->broker->publish("{$prefix}/{$agent->identifier}/cmd", json_encode($command));
        if (in_array($command['cmd'], ['install', 'provision'], true)) {
            // The page shows "waiting for the agent" until the agent reports
            // the job, and an error when it never does (agent stopped, old
            // agent, port gone): the admin never waits forever.
            Cache::put($this->commandKey($agent, $command['port']), [
                'kind' => $command['cmd'], 'sent_at' => now()->timestamp,
            ], now()->addMinutes(30));
        }
    }

    private function commandKey(UsbAgent $agent, string $port): string
    {
        return "usb-command:{$agent->identifier}:{$port}";
    }
}
