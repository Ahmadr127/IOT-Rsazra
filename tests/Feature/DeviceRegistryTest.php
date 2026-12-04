<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class DeviceRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_register_a_device_and_see_its_secret_once(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($admin)->post(route('devices.store'), [
            'identifier' => 'AC-SERVER-01',
            'name' => 'Server Room AC',
            'device_type' => 'temperature_monitor',
            'location' => 'Server room',
            'description' => 'ESP32 with two DS18B20 sensors',
            'is_enabled' => '1',
            'temp_high' => '28.5',
            'delta_min' => '2',
            'confirm_seconds' => '10',
            'clear_seconds' => '15',
            'online_timeout_seconds' => '90',
        ]);

        $device = Device::query()->where('identifier', 'AC-SERVER-01')->firstOrFail();
        $encryptedToken = $response->getSession()->get('issuedDeviceToken');
        $token = Crypt::decryptString($encryptedToken);

        $response->assertRedirect(route('devices.show', $device));
        $this->assertNotSame($token, $encryptedToken);
        $this->assertIsString($token);
        $this->assertSame(64, strlen($token));
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $token);
        $this->assertSame(hash('sha256', $token), $device->api_token_hash);
        $this->assertNotSame($token, $device->api_token_hash);
        $this->assertArrayNotHasKey('api_token_hash', $device->toArray());

        $this->get(route('devices.show', $device))->assertOk()->assertSeeText($token);
        $this->get(route('devices.show', $device))->assertOk()->assertDontSee($token);
    }

    public function test_operator_can_regenerate_a_device_token_and_old_token_is_replaced(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);
        $oldToken = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-02', hash('sha256', $oldToken));

        $response = $this->actingAs($operator)->post(route('devices.credentials.regenerate', $device));
        $encryptedToken = $response->getSession()->get('issuedDeviceToken');
        $newToken = Crypt::decryptString($encryptedToken);

        $response->assertRedirect(route('devices.show', $device));
        $this->assertNotSame($newToken, $encryptedToken);
        $this->assertIsString($newToken);
        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame(hash('sha256', $newToken), $device->fresh()->api_token_hash);
        $this->get(route('devices.show', $device))->assertSeeText($newToken);
        $this->get(route('devices.show', $device))->assertDontSee($newToken);
    }

    public function test_viewer_cannot_manage_devices(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)
            ->get(route('devices.create'))
            ->assertForbidden();
    }

    public function test_operator_can_disable_and_reenable_a_device(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);
        $device = $this->makeDevice('AC-SERVER-05', hash('sha256', bin2hex(random_bytes(32))));

        $this->actingAs($operator)
            ->patch(route('devices.status.update', $device), ['is_enabled' => '0'])
            ->assertRedirect();
        $this->assertFalse($device->fresh()->is_enabled);

        $this->patch(route('devices.status.update', $device), ['is_enabled' => '1'])
            ->assertRedirect();
        $this->assertTrue($device->fresh()->is_enabled);
    }

    public function test_duplicate_device_identifier_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->makeDevice('AC-SERVER-06', hash('sha256', bin2hex(random_bytes(32))));

        $this->actingAs($admin)
            ->from(route('devices.create'))
            ->post(route('devices.store'), [
                'identifier' => 'AC-SERVER-06',
                'name' => 'Duplicate',
                'device_type' => 'temperature_monitor',
            ])
            ->assertSessionHasErrors('identifier');
    }

    public function test_editing_a_device_never_changes_its_identifier(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $device = $this->makeDevice('AC-SERVER-07', hash('sha256', bin2hex(random_bytes(32))));

        $this->actingAs($admin)
            ->put(route('devices.update', $device), [
                'identifier' => 'RENAMED-01',
                'name' => 'Renamed AC',
                'device_type' => 'temperature_monitor',
                'temp_high' => '28',
                'delta_min' => '2',
                'confirm_seconds' => '10',
                'clear_seconds' => '15',
                'online_timeout_seconds' => '90',
            ])
            ->assertRedirect(route('devices.index'));

        $device->refresh();
        $this->assertSame('AC-SERVER-07', $device->identifier);
        $this->assertSame('Renamed AC', $device->name);
    }

    public function test_device_status_is_offline_when_disabled_or_last_seen_is_stale(): void
    {
        config(['devices.online_timeout_seconds' => 120]);
        $device = $this->makeDevice('AC-SERVER-03', hash('sha256', bin2hex(random_bytes(32))));
        $device->forceFill(['last_seen_at' => now()]);

        $this->assertTrue($device->isOnline());

        $device->last_seen_at = now()->subSeconds(121);
        $this->assertFalse($device->isOnline());

        $device->last_seen_at = now();
        $device->is_enabled = false;
        $this->assertFalse($device->isOnline());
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
