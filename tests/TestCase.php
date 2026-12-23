<?php

namespace Tests;

use App\Services\Mqtt\BrokerAccounts;
use App\Services\Mqtt\LobbyLogin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Safety net: tests refresh the database, so refuse to boot against
     * anything that is not a dedicated *_test database. This runs before
     * RefreshDatabase touches any table.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $config = $app['config'];
        $database = (string) $config->get('database.connections.'.$config->get('database.default').'.database');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to run tests against database [{$database}]; use a *_test database.");
        }

        // Never touch the real MQTT broker: the lobby login works unless a test says otherwise.
        $app->instance(LobbyLogin::class, new LobbyLogin(new class extends BrokerAccounts
        {
            public function lobbyLogin(): string
            {
                return LobbyLogin::OK;
            }
        }));

        return $app;
    }
}
