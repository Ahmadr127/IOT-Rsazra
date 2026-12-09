<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DeviceAdoption;
use App\Services\DeviceIngest;
use App\Services\ListenerHealth;
use App\Services\ReadingSummaries;
use App\Services\Usb\UsbAgents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Throwable;

// Long-running: keep it open in its own terminal, like `reverb:start`.
class MqttListen extends Command
{
    protected $signature = 'mqtt:listen';

    protected $description = 'Receive device readings, status and adoption requests from the MQTT broker';

    private const SUMMARY_EVERY_SECONDS = 600;

    public function handle(DeviceIngest $ingest, DeviceAdoption $adoption, ReadingSummaries $summaries, UsbAgents $agents): int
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
                $handle = fn ($topic, $message) => $this->handleMessage($ingest, $adoption, $topic, $message);
                $client->subscribe("{$prefix}/+/reading", $handle, 0);
                $client->subscribe("{$prefix}/+/status", $handle, 1);
                $client->subscribe("{$prefix}/+/info", $handle, 1);
                $client->subscribe("{$lobby}/hello/+", fn ($topic, $message) => $this->handleHello($adoption, $topic, $message), 1);
                // USB agents: the boards plugged into their PC ("Pasang via USB").
                $client->subscribe("{$agentsPrefix}/+/ports", fn ($topic, $message) => $this->handleAgent($agents, $topic, $message), 1);
                $client->subscribe("{$agentsPrefix}/+/status", fn ($topic, $message) => $this->handleAgent($agents, $topic, $message), 1);

                // Pages show "server" instead of blaming devices once this
                // heartbeat stops (listener stopped or broker unreachable).
                ListenerHealth::connected();
                $lastBeat = time();

                // Hourly summaries and clean-up run inside this process, so no
                // extra scheduler terminal is needed.
                $lastSummary = 0;
                $client->registerLoopEventHandler(function () use (&$lastSummary, &$lastBeat, $summaries, $adoption) {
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

    private function handleAgent(UsbAgents $agents, string $topic, string $message): void
    {
        $parts = explode('/', $topic);
        $kind = array_pop($parts);
        $identifier = array_pop($parts);
        try {
            $kind === 'ports' ? $agents->recordPorts($identifier, $message) : $agents->recordStatus($identifier, $message);
        } catch (Throwable $e) {
            Log::error("USB agent {$kind} from {$identifier} failed: ".$e->getMessage());
        }
    }

    private function handleHello(DeviceAdoption $adoption, string $topic, string $message): void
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
    }

    private function handleMessage(DeviceIngest $ingest, DeviceAdoption $adoption, string $topic, string $message): void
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
