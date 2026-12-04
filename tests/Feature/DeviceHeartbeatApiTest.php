<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceHeartbeatApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_device_token_updates_last_seen_without_returning_the_token(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));

        $response = $this->heartbeat($device->identifier, $token);

        $response->assertOk()
            ->assertJsonPath('data.device_id', $device->identifier)
            ->assertJsonPath('data.status', 'online')
            ->assertJsonStructure(['data' => ['device_id', 'status', 'server_time']])
            ->assertDontSee($token);
        $this->assertGuest();

        $this->assertNotNull($device->fresh()->last_seen_at);
        $freshDevice = $device->fresh();
        $this->assertTrue(
            $freshDevice->isOnline(),
            sprintf('enabled=%s, last_seen_at=%s, now=%s, timeout=%s', $freshDevice->is_enabled ? 'true' : 'false', $freshDevice->last_seen_at?->toIso8601String() ?? 'null', now()->toIso8601String(), config('devices.online_timeout_seconds'))
        );
    }

    public function test_unknown_device_returns_a_distinct_not_found_error(): void
    {
        $response = $this->heartbeat('UNKNOWN-DEVICE', bin2hex(random_bytes(32)));

        $response->assertNotFound()
            ->assertJsonPath('error.code', 'device_not_found')
            ->assertJsonMissingPath('data');
    }

    public function test_invalid_token_returns_a_distinct_unauthorized_error(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-02', hash('sha256', bin2hex(random_bytes(32))));

        $this->heartbeat($device->identifier, $token)
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_device_token');

        $this->assertNull($device->fresh()->last_seen_at);
    }

    public function test_disabled_device_returns_a_distinct_forbidden_error_and_is_not_updated(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-03', hash('sha256', $token), false);

        $this->heartbeat($device->identifier, $token)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'device_disabled');

        $this->assertNull($device->fresh()->last_seen_at);
    }

    public function test_heartbeat_does_not_accept_a_payload(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-04', hash('sha256', $token));

        $response = $this->call('POST', route('api.devices.heartbeat', $device->identifier), [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'application/json',
        ], '{"temperature":23.4}');

        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'heartbeat_payload_not_supported');

        $this->assertNull($device->fresh()->last_seen_at);
    }

    private function heartbeat(string $identifier, string $token)
    {
        return $this->call('POST', route('api.devices.heartbeat', $identifier), [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);
    }

    private function makeDevice(string $identifier, string $tokenHash, bool $enabled = true): Device
    {
        return Device::query()->create([
            'identifier' => $identifier,
            'name' => $identifier,
            'device_type' => 'temperature_monitor',
            'is_enabled' => $enabled,
            'api_token_hash' => $tokenHash,
        ]);
    }
}
