<?php

namespace App\Console\Commands;

use App\Services\Mqtt\LobbyLogin;
use Illuminate\Console\Command;

// Started by mqtt:listen now and then, as its own process: the listener keeps
// the .env it started with, and must not "repair" the account back to an old
// MQTT_LOBBY_PASSWORD.
class MqttLobby extends Command
{
    protected $signature = 'mqtt:lobby';

    protected $description = 'Check that the broker accepts the login of new boards, and repair it when it does not';

    public function handle(LobbyLogin $lobby): int
    {
        $state = $lobby->ensure();
        match ($state) {
            LobbyLogin::OK => $this->info('Lobby login accepted.'),
            LobbyLogin::REPAIRED => $this->warn('Lobby login was refused; repaired.'),
            LobbyLogin::FAILED => $this->error('Lobby login is refused and could not be repaired; see the log.'),
            default => $this->warn('Lobby login not checked: MQTT is not configured or the broker did not answer.'),
        };

        return $state === LobbyLogin::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
