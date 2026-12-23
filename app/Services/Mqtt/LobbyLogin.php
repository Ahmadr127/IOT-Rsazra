<?php

namespace App\Services\Mqtt;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

// New boards log in to the broker with one shared "lobby" account, whose
// password the website writes to them. When the broker's copy differs from
// MQTT_LOBBY_PASSWORD (changed in .env, or the broker lost its accounts), every
// new board is refused. This tries that login the way a board does, and resets
// the account when it is refused (the same repair as php artisan mqtt:setup).
//
// Runs before a board is given its settings, when a board says it is refused
// (UsbBrowserController), and from mqtt:listen through php artisan mqtt:lobby.
class LobbyLogin
{
    public const OK = 'ok';

    public const REFUSED = 'refused';

    /** Not configured, or the broker could not be asked: nothing to conclude. */
    public const UNKNOWN = 'unknown';

    public const REPAIRED = 'repaired';

    public const FAILED = 'failed';

    public function __construct(private BrokerAccounts $broker) {}

    /** Never throws. @return self::OK|self::UNKNOWN|self::REPAIRED|self::FAILED */
    public function ensure(): string
    {
        $state = $this->broker->lobbyLogin();
        if ($state !== self::REFUSED) {
            return $state;
        }
        try {
            // One repair at a time: two at once would delete each other's account.
            return Cache::lock('mqtt-lobby-repair', 60)->block(15, fn () => $this->repair());
        } catch (LockTimeoutException) {
            return self::FAILED;
        } catch (Throwable $e) {
            Log::error('Repairing the lobby login failed: '.$e->getMessage());

            return self::FAILED;
        }
    }

    private function repair(): string
    {
        // Refused for a moment only: somebody else just repaired it, or
        // mqtt:setup is replacing the account right now.
        Sleep::for(1)->second();
        $state = $this->broker->lobbyLogin();
        if ($state !== self::REFUSED) {
            return $state;
        }
        $this->broker->ensureLobby();
        $state = $this->broker->lobbyLogin();
        if ($state !== self::OK) {
            Log::error('The broker still refuses the lobby login after it was reset.');

            return self::FAILED;
        }
        Log::warning('The broker refused the lobby login of new boards (its password differed from MQTT_LOBBY_PASSWORD, or the account was gone). The account was reset.');

        return self::REPAIRED;
    }
}
