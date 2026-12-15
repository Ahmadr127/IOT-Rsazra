<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DeviceAdoption;
use App\Services\Mqtt\BrokerAccounts;
use App\Services\SimsIntegration;
use Illuminate\Console\Command;

class MqttSetup extends Command
{
    protected $signature = 'mqtt:setup
        {--device= : Also create or replace the broker account of this device}
        {--token-stdin : Read that device\'s API token from standard input instead of prompting}';

    protected $description = 'Prepare broker permissions for the website, the adoption lobby, and optionally a device account';

    public function handle(BrokerAccounts $broker, DeviceAdoption $adoption, SimsIntegration $sims): int
    {
        $broker->ensureBackendRole();
        $this->info('Website account can now read all device topics and the adoption lobby.');

        if ($broker->lobbyIsConfigured()) {
            $broker->ensureLobby();
            $this->info('Lobby account for new boards is ready.');
        } else {
            $this->warn('MQTT_LOBBY_PASSWORD is not set: new boards cannot announce themselves.');
        }

        foreach (Device::query()->with('channels')->get() as $existing) {
            $broker->syncRole($existing);
            $adoption->publishConfig($existing);
        }
        $this->info('Device permissions refreshed and sensor setups sent.');
        $count = $sims->publishAll();
        $this->info("SIMS setup sent to {$count} device(s) with a SIMS account.");

        if (! $identifier = $this->option('device')) {
            return self::SUCCESS;
        }

        $device = Device::query()->where('identifier', $identifier)->first();
        if (! $device) {
            $this->error("Unknown device {$identifier}.");

            return self::FAILURE;
        }

        $token = $this->option('token-stdin')
            ? trim((string) stream_get_contents(STDIN))
            : (string) $this->secret("API token of {$identifier}");

        // Never create a broker login that the website itself would reject.
        if (! is_string($device->api_token_hash) || ! hash_equals($device->api_token_hash, hash('sha256', $token))) {
            $this->error('That token does not match the device. Nothing was changed.');

            return self::FAILURE;
        }

        $broker->syncDevice($device, $token);
        $this->info("Broker account for {$identifier} is ready.");

        return self::SUCCESS;
    }
}
