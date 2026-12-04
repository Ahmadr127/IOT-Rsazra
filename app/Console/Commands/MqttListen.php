<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DeviceIngest;
use App\Services\ReadingSummaries;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Throwable;

// Long-running: keep it open in its own terminal, like `reverb:start`.
class MqttListen extends Command
{
    protected $signature = 'mqtt:listen';

    protected $description = 'Receive device readings, events and online/offline status from the MQTT broker';

    private const SUMMARY_EVERY_SECONDS = 600;

    public function handle(DeviceIngest $ingest, ReadingSummaries $summaries): int
    {
        $prefix = config('mqtt.topic_prefix');

        while (true) {
            try {
                $client = new MqttClient(config('mqtt.host'), config('mqtt.port'), config('mqtt.client_id').'-listener');
                $client->connect((new ConnectionSettings)
                    ->setUsername(config('mqtt.username'))
                    ->setPassword(config('mqtt.password'))
                    ->setKeepAliveInterval(30)
                    ->setConnectTimeout(5), true);
                $this->info('Connected to MQTT broker '.config('mqtt.host').':'.config('mqtt.port').", listening on {$prefix}/#");

                // Devices only send raw readings; ALARM/NORMAL/SENSOR_FAULT are
                // decided here. Events from older firmware are not subscribed.
                $client->subscribe("{$prefix}/+/reading", fn ($topic, $message) => $this->handleMessage($ingest, $topic, $message), 0);
                $client->subscribe("{$prefix}/+/status", fn ($topic, $message) => $this->handleMessage($ingest, $topic, $message), 1);

                // Hourly summaries and clean-up run inside this process, so no
                // extra scheduler terminal is needed.
                $lastSummary = 0;
                $client->registerLoopEventHandler(function () use (&$lastSummary, $summaries) {
                    if (time() - $lastSummary < self::SUMMARY_EVERY_SECONDS) {
                        return;
                    }
                    $lastSummary = time();
                    try {
                        $summaries->run();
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

    private function handleMessage(DeviceIngest $ingest, string $topic, string $message): void
    {
        // The broker only lets a device publish under its own identifier, so
        // the topic identifies the sender.
        $parts = explode('/', $topic);
        $kind = array_pop($parts);
        $identifier = array_pop($parts);

        $device = Device::query()->where('identifier', $identifier)->first();
        if (! $device || ! $device->is_enabled) {
            return;
        }

        try {
            if ($kind === 'status') {
                $ingest->recordConnection($device, trim($message) === 'online');
                $this->line("{$identifier} {$message}");

                return;
            }

            $data = json_decode($message, true);
            $validator = Validator::make(is_array($data) ? $data : [], DeviceIngest::readingRules());
            if ($validator->fails()) {
                $this->warn("Ignored reading from {$identifier}: ".$validator->errors()->first());

                return;
            }

            $before = $device->live_state;
            $ingest->recordReading($device, $validator->validated());
            if ($device->live_state !== $before) {
                $this->line(now()->inDisplayTz()->format('H:i:s')." {$identifier} {$device->live_state}");
            }
        } catch (Throwable $e) {
            Log::error("MQTT {$kind} from {$identifier} failed: ".$e->getMessage());
            $this->error("Failed to store {$kind} from {$identifier}: ".$e->getMessage());
        }
    }
}
