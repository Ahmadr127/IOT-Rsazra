<?php

namespace Tests\Feature;

use App\Services\Mqtt\BrokerAccounts;
use App\Services\Mqtt\LobbyLogin;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

// The shared login of new boards is repaired when the broker refuses it. No
// broker: a stand-in answers each login try from a list.
class LobbyLoginTest extends TestCase
{
    /** @param list<string> $answers */
    private function broker(array $answers, bool $broken = false): BrokerAccounts
    {
        Sleep::fake();

        return new class($answers, $broken) extends BrokerAccounts
        {
            public int $resets = 0;

            public function __construct(public array $answers, private bool $broken) {}

            public function lobbyLogin(): string
            {
                return array_shift($this->answers);
            }

            public function ensureLobby(): void
            {
                if ($this->broken) {
                    throw new RuntimeException('not allowed');
                }
                $this->resets++;
            }
        };
    }

    public function test_only_a_refused_login_is_repaired(): void
    {
        $cases = [
            // tries, expected result, account reset
            [['ok'], 'ok', 0],
            [['unknown'], 'unknown', 0],
            [['refused', 'refused', 'ok'], 'repaired', 1],
            // Refused for a moment only: repaired by somebody else meanwhile.
            [['refused', 'ok'], 'ok', 0],
            [['refused', 'refused', 'refused'], 'failed', 1],
        ];
        foreach ($cases as [$answers, $result, $resets]) {
            $broker = $this->broker($answers);
            $this->assertSame($result, (new LobbyLogin($broker))->ensure());
            $this->assertSame($resets, $broker->resets);
            $this->assertSame([], $broker->answers);
        }
    }

    public function test_repair_that_breaks_is_reported_not_thrown(): void
    {
        $this->app->instance(LobbyLogin::class, new LobbyLogin($this->broker(['refused', 'refused'], broken: true)));
        $this->artisan('mqtt:lobby')->assertFailed();
    }

    public function test_nothing_is_tried_without_a_broker_or_lobby_password(): void
    {
        $this->assertSame('unknown', (new BrokerAccounts)->lobbyLogin());
    }
}
