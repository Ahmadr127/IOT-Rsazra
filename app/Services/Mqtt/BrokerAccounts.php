<?php

namespace App\Services\Mqtt;

use App\Models\Device;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\MqttClient;
use RuntimeException;

// Manages device accounts on Mosquitto through its dynamic-security plugin.
// Each device may only publish under its own topic and read its own /cmd topic.
class BrokerAccounts
{
    private const CONTROL_TOPIC = '$CONTROL/dynamic-security/v1';

    public const BACKEND_ROLE = 'iot-backend';

    public function isConfigured(): bool
    {
        return filled(config('mqtt.username')) && filled(config('mqtt.password'));
    }

    // Lets the website's own account read every device topic and send commands.
    public function ensureBackendRole(): void
    {
        $prefix = config('mqtt.topic_prefix');

        $this->run([
            ['command' => 'deleteRole', 'rolename' => self::BACKEND_ROLE],
        ], ignoreErrors: true);
        $this->run([
            ['command' => 'createRole', 'rolename' => self::BACKEND_ROLE, 'acls' => [
                ['acltype' => 'subscribePattern', 'topic' => "{$prefix}/#", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/+/cmd", 'allow' => true],
            ]],
            ['command' => 'addClientRole', 'username' => config('mqtt.username'), 'rolename' => self::BACKEND_ROLE],
        ]);
    }

    // (Re)creates the device's role. Needs no token, so it can run any time.
    public function syncRole(Device $device): void
    {
        $id = $device->identifier;
        $prefix = config('mqtt.topic_prefix');
        $role = "device-{$id}";

        $this->run([['command' => 'deleteRole', 'rolename' => $role]], ignoreErrors: true);
        $this->run([
            ['command' => 'createRole', 'rolename' => $role, 'acls' => [
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/{$id}/#", 'allow' => true],
                ['acltype' => 'subscribeLiteral', 'topic' => "{$prefix}/{$id}/cmd", 'allow' => true],
            ]],
            ['command' => 'addClientRole', 'username' => $id, 'rolename' => $role],
        ], ignoreErrors: true);
    }

    // Creates or replaces the device's account. Needs the plain token, which is
    // only known when it is generated.
    public function syncDevice(Device $device, string $token): void
    {
        $id = $device->identifier;

        $this->run([['command' => 'deleteClient', 'username' => $id]], ignoreErrors: true);
        $this->run([['command' => 'createClient', 'username' => $id, 'password' => $token]]);
        $this->syncRole($device);
        $this->setEnabled($device);
    }

    public function setEnabled(Device $device): void
    {
        $this->run([[
            'command' => $device->is_enabled ? 'enableClient' : 'disableClient',
            'username' => $device->identifier,
        ]]);
    }

    private function withClient(callable $use): void
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('MQTT_USERNAME / MQTT_PASSWORD are not set.');
        }

        $client = new MqttClient(config('mqtt.host'), config('mqtt.port'), config('mqtt.client_id').'-admin-'.bin2hex(random_bytes(3)));
        $client->connect((new ConnectionSettings)
            ->setUsername(config('mqtt.username'))
            ->setPassword(config('mqtt.password'))
            ->setConnectTimeout(3), true);
        $use($client);
        try {
            // Let QoS 1 deliveries complete before disconnecting.
            $client->loop(true, true);
            $client->disconnect();
        } catch (DataTransferException) {
            // Changing a role this account holds makes the broker drop the
            // connection afterwards; the commands themselves were answered.
        }
    }

    /**
     * Sends dynamic-security commands and waits for the broker's answer.
     *
     * @param  array<int, array<string, mixed>>  $commands
     */
    private function run(array $commands, bool $ignoreErrors = false): void
    {
        $responses = null;
        $this->withClient(function (MqttClient $client) use ($commands, &$responses) {
            $client->subscribe(self::CONTROL_TOPIC.'/response', function (string $topic, string $message) use (&$responses, $client) {
                $responses = json_decode($message, true)['responses'] ?? [];
                $client->interrupt();
            }, 1);
            $client->publish(self::CONTROL_TOPIC, json_encode(['commands' => $commands]), 1);

            $deadline = microtime(true) + 5;
            $client->registerLoopEventHandler(function (MqttClient $c) use ($deadline) {
                if (microtime(true) > $deadline) {
                    $c->interrupt();
                }
            });
            $client->loop(true);
        });

        if ($responses === null) {
            throw new RuntimeException('The MQTT broker did not answer the dynamic-security request.');
        }

        if (! $ignoreErrors) {
            foreach ($responses as $response) {
                if (! empty($response['error'])) {
                    throw new RuntimeException("Broker rejected {$response['command']}: {$response['error']}");
                }
            }
        }
    }
}
