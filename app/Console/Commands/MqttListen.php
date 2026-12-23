<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DeviceAdoption;
use App\Services\DeviceIngest;
use App\Services\ListenerHealth;
use App\Services\ReadingSummaries;
use App\Services\RegistrationProbation;
use App\Services\SimsIntegration;
use App\Services\Usb\UsbAgents;
use App\Services\Usb\UsbInstalls;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Throwable;

// Long-running: keep it open in its own terminal (or run start.bat).
class MqttListen extends Command
{
    protected $signature = 'mqtt:listen';

    protected $description = 'Receive device readings, status and adoption requests from the MQTT broker';

    private const SUMMARY_EVERY_SECONDS = 600;

    /** "Pasang & daftarkan" timeouts are checked this often (and on every related message). */
    private const INSTALLS_EVERY_SECONDS = 3;

    /** Does the broker still accept new boards? Also checked on every (re)connect, so after a broker restart. */
    private const LOBBY_EVERY_SECONDS = 300;

    private ?InvokedProcess $lobbyCheck = null;

    private int $lastLobbyCheck = 0;

    public function handle(DeviceIngest $ingest, DeviceAdoption $adoption, ReadingSummaries $summaries, UsbAgents $agents, UsbInstalls $installs, RegistrationProbation $probation, SimsIntegration $sims): int
    {
        $prefix = config('mqtt.topic_prefix');
        $lobby = config('mqtt.lobby_prefix');
        $agentsPrefix = config('mqtt.agents_prefix');

        while (true) {
            try {
                // Random suffix: a predictable client ID could be taken over
                // (and this listener kicked off) by anyone who can log in.
                $client = new MqttClient(config('mqtt.host'), config('mqtt.port'), config('mqtt.client_id').'-listener-'.bin2hex(random_bytes(4)));
                $client->connect((new ConnectionSettings)
                    ->setUsername(config('mqtt.username'))
                    ->setPassword(config('mqtt.password'))
                    ->setKeepAliveInterval(30)
                    ->setConnectTimeout(5), true);
                $this->info('Connected to MQTT broker '.config('mqtt.host').':'.config('mqtt.port').", listening on {$prefix}/#");

                // Devices only send raw readings; ALARM/NORMAL/SENSOR_FAULT are
                // decided here. Events from older firmware are not subscribed.
                $handle = fn ($topic, $message) => $this->handleMessage($ingest, $adoption, $sims, $topic, $message);
                $client->subscribe("{$prefix}/+/reading", $handle, 0);
                $client->subscribe("{$prefix}/+/status", $handle, 1);
                $client->subscribe("{$prefix}/+/info", $handle, 1);
                $client->subscribe("{$lobby}/hello/+", fn ($topic, $message) => $this->handleHello($adoption, $installs, $topic, $message), 1);
                // USB agents: the boards plugged into their PC ("Pasang via USB").
                $client->subscribe("{$agentsPrefix}/+/ports", fn ($topic, $message) => $this->handleAgent($agents, $installs, $topic, $message), 1);
                $client->subscribe("{$agentsPrefix}/+/status", fn ($topic, $message) => $this->handleAgent($agents, $installs, $topic, $message), 1);

                // Pages show "server" instead of blaming devices once this
                // heartbeat stops (listener stopped or broker unreachable).
                ListenerHealth::connected();
                $lastBeat = time();

                // Hourly summaries and clean-up run inside this process, so no
                // extra scheduler terminal is needed.
                $lastSummary = 0;
                $lastInstalls = 0;
                $this->lastLobbyCheck = 0;
                $client->registerLoopEventHandler(function () use (&$lastSummary, &$lastBeat, &$lastInstalls, $summaries, $adoption, $installs, $probation) {
                    if (time() - $lastInstalls >= self::INSTALLS_EVERY_SECONDS) {
                        $lastInstalls = time();
                        // New devices without any working sensor: cancel the registration.
                        try {
                            $probation->check();
                        } catch (Throwable $e) {
                            Log::error('Registration probation check failed: '.$e->getMessage());
                        }
                        $this->advanceInstalls($installs);
                        $this->checkLobby();
                    }
                    if (time() - $lastBeat >= ListenerHealth::BEAT_SECONDS) {
                        $lastBeat = time();
                        try {
                            ListenerHealth::beat();
                        } catch (Throwable $e) {
                            Log::error('Listener heartbeat failed: '.$e->getMessage());
                        }
                    }
                    if (time() - $lastSummary < self::SUMMARY_EVERY_SECONDS) {
                        return;
                    }
                    $lastSummary = time();
                    try {
                        $summaries->run();
                        $adoption->prune();
                    } catch (Throwable $e) {
                        Log::error('Reading summary failed: '.$e->getMessage());
                    }
                });
                $client->loop(true);
            } catch (Throwable $e) {
                $this->error('MQTT connection problem: '.$e->getMessage().' (retrying in 5 s)');
                sleep(5);
            }
        }
    }

    // In a process of its own (see MqttLobby), so messages are not held up either.
    private function checkLobby(): void
    {
        try {
            if ($this->lobbyCheck) {
                if ($this->lobbyCheck->running()) {
                    return;
                }
                $result = $this->lobbyCheck->wait();
                $this->lobbyCheck = null;
                if ($result->failed() || str_contains($result->output(), 'repaired')) {
                    $this->warn(now()->inDisplayTz()->format('H:i:s').' '.trim($result->output().$result->errorOutput()));
                }
            }
            if (time() - $this->lastLobbyCheck < self::LOBBY_EVERY_SECONDS) {
                return;
            }
            $this->lastLobbyCheck = time();
            // Without this the child inherits the MQTT_* values this process
            // read from .env when it started, instead of reading them again.
            $own = array_filter(array_keys($_ENV + $_SERVER), fn ($name) => str_starts_with((string) $name, 'MQTT_'));
            $this->lobbyCheck = Process::path(base_path())->timeout(60)
                ->env(array_fill_keys($own, false))
                ->start([PHP_BINARY, 'artisan', 'mqtt:lobby']);
        } catch (Throwable $e) {
            $this->lobbyCheck = null;
            Log::error('Lobby login check failed: '.$e->getMessage());
        }
    }

    private function handleAgent(UsbAgents $agents, UsbInstalls $installs, string $topic, string $message): void
    {
        $parts = explode('/', $topic);
        $kind = array_pop($parts);
        $identifier = array_pop($parts);
        try {
            $kind === 'ports' ? $agents->recordPorts($identifier, $message) : $agents->recordStatus($identifier, $message);
        } catch (Throwable $e) {
            Log::error("USB agent {$kind} from {$identifier} failed: ".$e->getMessage());
        }
        $this->advanceInstalls($installs);
    }

    private function handleHello(DeviceAdoption $adoption, UsbInstalls $installs, string $topic, string $message): void
    {
        $claim = substr($topic, strrpos($topic, '/') + 1);
        try {
            $pending = $adoption->recordHello($claim, $message);
            if ($pending && $pending->wasRecentlyCreated) {
                $this->line(now()->inDisplayTz()->format('H:i:s')." Perangkat baru menunggu pendaftaran: {$pending->mac_address} (kode {$pending->code})");
            }
        } catch (Throwable $e) {
            Log::error('Lobby hello failed: '.$e->getMessage());
            $this->error('Failed to store lobby hello: '.$e->getMessage());
        }
        $this->advanceInstalls($installs);
    }

    // "Pasang & daftarkan": registers boards flashed with that button once they show up.
    private function advanceInstalls(UsbInstalls $installs): void
    {
        try {
            $installs->advance();
        } catch (Throwable $e) {
            Log::error('Pasang & daftarkan check failed: '.$e->getMessage());
        }
    }

    private function handleMessage(DeviceIngest $ingest, DeviceAdoption $adoption, SimsIntegration $sims, string $topic, string $message): void
    {
        // The broker only lets a device publish under its own identifier, so
        // the topic identifies the sender.
        $parts = explode('/', $topic);
        $kind = array_pop($parts);
        $identifier = array_pop($parts);

        $device = Device::query()->with('channels')->where('identifier', $identifier)->first();
        // A released board keeps sending until it receives its reset.
        if (! $device || ! $device->is_enabled || $device->release_pending) {
            return;
        }

        try {
            if ($kind === 'status') {
                $online = trim($message) === 'online';
                $ingest->recordConnection($device, $online);
                if ($online) {
                    $adoption->confirmOnline($device);
                }
                $this->line("{$identifier} {$message}");

                return;
            }

            if ($kind === 'info') {
                $adoption->recordInfo($device, $message);
                // Firmware 2.5.0: SIMS setup version and last SIMS attempt.
                $sims->recordInfo($device, $message);

                return;
            }

            $data = json_decode($message, true);
            $values = DeviceIngest::parse($device, is_array($data) ? $data : []);
            if (is_string($values)) {
                $this->warn("Ignored reading from {$identifier}: {$values}");

                return;
            }

            $before = $device->live_state;
            $ingest->recordReading($device, $data);
            if ($device->live_state !== $before) {
                $this->line(now()->inDisplayTz()->format('H:i:s')." {$identifier} {$device->live_state}");
            }
        } catch (Throwable $e) {
            Log::error("MQTT {$kind} from {$identifier} failed: ".$e->getMessage());
            $this->error("Failed to store {$kind} from {$identifier}: ".$e->getMessage());
        }
    }
}
