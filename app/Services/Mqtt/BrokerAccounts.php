<?php

namespace App\Services\Mqtt;

use App\Models\Device;
use App\Models\UsbAgent;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\MqttClient;
use RuntimeException;
use Throwable;

// Manages accounts on Mosquitto through its dynamic-security plugin.
// - Each adopted device may only publish its own /reading, /status and /info
//   and read its own /cmd, /config and /sims (its SIMS account, see
//   App\Services\SimsIntegration).
// - The shared "lobby" account (used by boards that are not adopted yet) may
//   only publish <lobby>/hello/<claim> and read <lobby>/reply/<claim>, where
//   the claim is the board's random client ID. The broker cannot tie the
//   topic to the client ID (see ensureLobby), so this relies on the claim
//   being secret: a board cannot read the login sent to another board.
// - Each USB agent may only publish its own <agents>/<id>/ports and /status
//   and read its own /cmd (which carries the Wi-Fi and lobby passwords for a
//   board it sets up).
class BrokerAccounts
{
    private const CONTROL_TOPIC = '$CONTROL/dynamic-security/v1';

    public const BACKEND_ROLE = 'iot-backend';

    public const LOBBY_ROLE = 'iot-lobby';

    public function isConfigured(): bool
    {
        return filled(config('mqtt.username')) && filled(config('mqtt.password'));
    }

    // Lets the website's own account read every device topic and send commands.
    public function ensureBackendRole(): void
    {
        $prefix = config('mqtt.topic_prefix');
        $lobby = config('mqtt.lobby_prefix');
        $agents = config('mqtt.agents_prefix');
        $username = config('mqtt.username');

        // Mosquitto 2.0.x drops the admin connection as soon as its own roles
        // change, before the dynamic-security reply arrives. The commands are
        // still applied, so allow that drop and verify the result afterwards.
        $this->run([
            ['command' => 'deleteRole', 'rolename' => self::BACKEND_ROLE],
        ], ignoreErrors: true, allowDisconnect: true);
        $this->run([
            ['command' => 'createRole', 'rolename' => self::BACKEND_ROLE, 'acls' => [
                ['acltype' => 'subscribePattern', 'topic' => "{$prefix}/#", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/+/cmd", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/+/config", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/+/sims", 'allow' => true],
                // Only to clear a released device's retained status and info.
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/+/status", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/+/info", 'allow' => true],
                ['acltype' => 'subscribePattern', 'topic' => "{$lobby}/hello/+", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$lobby}/reply/+", 'allow' => true],
                ['acltype' => 'subscribePattern', 'topic' => "{$agents}/+/ports", 'allow' => true],
                ['acltype' => 'subscribePattern', 'topic' => "{$agents}/+/status", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$agents}/+/cmd", 'allow' => true],
                // Only to clear a deleted agent's retained ports and status.
                ['acltype' => 'publishClientSend', 'topic' => "{$agents}/+/ports", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$agents}/+/status", 'allow' => true],
            ]],
            ['command' => 'addClientRole', 'username' => $username, 'rolename' => self::BACKEND_ROLE],
        ], allowDisconnect: true);

        $responses = $this->ask([['command' => 'getClient', 'username' => $username]]);
        $roles = $responses[0]['data']['client']['roles'] ?? [];
        if (! in_array(self::BACKEND_ROLE, array_column($roles, 'rolename'), true)) {
            throw new RuntimeException("The MQTT broker did not give the {$username} account the ".self::BACKEND_ROLE.' role.');
        }
    }

    public function lobbyIsConfigured(): bool
    {
        return filled(config('mqtt.lobby_password'));
    }

    // (Re)creates the shared lobby account with the password from .env
    // (MQTT_LOBBY_PASSWORD, also built into the firmware as lobby_password).
    public function ensureLobby(): void
    {
        if (! $this->lobbyIsConfigured()) {
            throw new RuntimeException('MQTT_LOBBY_PASSWORD is not set.');
        }
        $lobby = config('mqtt.lobby_prefix');
        $username = config('mqtt.lobby_username');

        $this->run([
            ['command' => 'deleteClient', 'username' => $username],
            ['command' => 'deleteRole', 'rolename' => self::LOBBY_ROLE],
        ], ignoreErrors: true);
        $this->run([
            ['command' => 'createRole', 'rolename' => self::LOBBY_ROLE, 'acls' => [
                // Mosquitto 2.0.x dynamic security does not replace %c in
                // ACL topics (it takes them literally), so "<lobby>/hello/%c"
                // would drop every hello. Use + instead: a board's claim
                // (its client ID) is 128 random bits that only the board and
                // the website know, so a lobby client still cannot read
                // another board's reply unless it already knows that claim.
                // Literal ACLs are checked before patterns: subscribing to
                // the wildcard itself ("<lobby>/reply/+" or "/#") is refused,
                // so nobody can listen to every reply.
                ['acltype' => 'subscribeLiteral', 'topic' => "{$lobby}/reply/+", 'allow' => false],
                ['acltype' => 'subscribeLiteral', 'topic' => "{$lobby}/reply/#", 'allow' => false],
                ['acltype' => 'publishClientSend', 'topic' => "{$lobby}/hello/+", 'allow' => true],
                ['acltype' => 'subscribePattern', 'topic' => "{$lobby}/reply/+", 'allow' => true],
            ]],
            ['command' => 'createClient', 'username' => $username, 'password' => config('mqtt.lobby_password'),
                'roles' => [['rolename' => self::LOBBY_ROLE]]],
        ]);
    }

    /**
     * Logs in to the lobby like a new board, with the password the website
     * gives those. @return LobbyLogin::OK|LobbyLogin::REFUSED|LobbyLogin::UNKNOWN
     */
    public function lobbyLogin(): string
    {
        if (! $this->isConfigured() || ! $this->lobbyIsConfigured()) {
            return LobbyLogin::UNKNOWN;
        }
        try {
            $client = new MqttClient(config('mqtt.host'), config('mqtt.port'), config('mqtt.client_id').'-lobby-'.bin2hex(random_bytes(4)));
            $client->connect((new ConnectionSettings)
                ->setUsername(config('mqtt.lobby_username'))
                ->setPassword(config('mqtt.lobby_password'))
                ->setConnectTimeout(3), true);
        } catch (ConnectingToBrokerFailedException $e) {
            return in_array($e->getCode(), [
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_INVALID_CREDENTIALS,
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_UNAUTHORIZED,
            ], true) ? LobbyLogin::REFUSED : LobbyLogin::UNKNOWN;
        } catch (Throwable) {
            return LobbyLogin::UNKNOWN;
        }
        try {
            $client->disconnect();
        } catch (Throwable) {
            // It was let in; that is all this wanted to know.
        }

        return LobbyLogin::OK;
    }

    // Disconnects every board in the lobby; they reconnect by themselves a
    // few seconds later and subscribe again (see DeviceAdoption::resendLogin).
    public function reconnectLobby(): void
    {
        $username = config('mqtt.lobby_username');
        $this->run([
            ['command' => 'disableClient', 'username' => $username],
            ['command' => 'enableClient', 'username' => $username],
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
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/{$id}/reading", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/{$id}/status", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/{$id}/info", 'allow' => true],
                ['acltype' => 'subscribeLiteral', 'topic' => "{$prefix}/{$id}/cmd", 'allow' => true],
                ['acltype' => 'subscribeLiteral', 'topic' => "{$prefix}/{$id}/config", 'allow' => true],
                ['acltype' => 'subscribeLiteral', 'topic' => "{$prefix}/{$id}/sims", 'allow' => true],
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

    // Removes the device's broker login (after "Lepas perangkat").
    public function deleteDevice(Device $device): void
    {
        $this->run([
            ['command' => 'deleteClient', 'username' => $device->identifier],
            ['command' => 'deleteRole', 'rolename' => "device-{$device->identifier}"],
        ], ignoreErrors: true);
    }

    // Creates or replaces a USB agent's account (password = its token).
    public function syncAgent(UsbAgent $agent, string $token): void
    {
        $id = $agent->identifier;
        $prefix = config('mqtt.agents_prefix');
        $role = "agent-role-{$id}";

        $this->run([
            ['command' => 'deleteClient', 'username' => $id],
            ['command' => 'deleteRole', 'rolename' => $role],
        ], ignoreErrors: true);
        $this->run([
            ['command' => 'createRole', 'rolename' => $role, 'acls' => [
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/{$id}/ports", 'allow' => true],
                ['acltype' => 'publishClientSend', 'topic' => "{$prefix}/{$id}/status", 'allow' => true],
                ['acltype' => 'subscribeLiteral', 'topic' => "{$prefix}/{$id}/cmd", 'allow' => true],
            ]],
            ['command' => 'createClient', 'username' => $id, 'password' => $token, 'roles' => [['rolename' => $role]]],
        ]);
    }

    public function deleteAgent(UsbAgent $agent): void
    {
        $this->run([
            ['command' => 'deleteClient', 'username' => $agent->identifier],
            ['command' => 'deleteRole', 'rolename' => "agent-role-{$agent->identifier}"],
        ], ignoreErrors: true);
    }

    // Publishes one message with the website's account. An empty retained
    // payload removes a retained message from the broker.
    public function publish(string $topic, string $payload, bool $retain = false): void
    {
        $this->withClient(fn (MqttClient $client) => $client->publish($topic, $payload, 1, $retain));
    }

    public function setEnabled(Device $device): void
    {
        $this->run([[
            'command' => $device->is_enabled ? 'enableClient' : 'disableClient',
            'username' => $device->identifier,
        ]]);
    }

    private function withClient(callable $use, bool $flush = true): void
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
            if ($flush) {
                // Let QoS 1 deliveries complete before disconnecting.
                $client->loop(true, true);
            }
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
    private function run(array $commands, bool $ignoreErrors = false, bool $allowDisconnect = false): void
    {
        $responses = $this->ask($commands, $allowDisconnect);

        if ($responses === null) {
            if ($allowDisconnect) {
                // The broker dropped the connection before replying; the
                // caller verifies the result over a fresh connection.
                return;
            }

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

    /**
     * Sends dynamic-security commands and returns the broker's responses.
     * With $allowDisconnect, a connection dropped by the broker (which happens
     * when the admin changes its own roles on Mosquitto 2.0.x) yields null
     * instead of an exception; the caller must then verify the result.
     *
     * @param  array<int, array<string, mixed>>  $commands
     * @return array<int, array<string, mixed>>|null
     */
    private function ask(array $commands, bool $allowDisconnect = false): ?array
    {
        $responses = null;
        try {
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
                // No flush: the answer says the commands arrived, and while subscribed that loop
                // only ends at the deadline. Registering (5 requests) then took 25 s, so the board's
                // second hello, sent before it had its login, looked like a lost login: resendLogin
                // replaced the password the board had just received, and it was locked out.
            }, flush: false);
        } catch (DataTransferException $e) {
            if (! $allowDisconnect) {
                throw $e;
            }

            return null;
        }

        return $responses;
    }
}
