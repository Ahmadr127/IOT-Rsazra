<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_viewer_cannot_manage_devices(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $device = $this->makeDevice('AC-SERVER-04');

        $this->actingAs($viewer)->get(route('devices.edit', $device))->assertForbidden();
        $this->actingAs($viewer)->post(route('devices.release', $device))->assertForbidden();
    }

    public function test_operator_can_disable_and_reenable_a_device(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);
        $device = $this->makeDevice('AC-SERVER-05');

        $this->actingAs($operator)
            ->patch(route('devices.status.update', $device), ['is_enabled' => '0'])
            ->assertRedirect();
        $this->assertFalse($device->fresh()->is_enabled);

        $this->patch(route('devices.status.update', $device), ['is_enabled' => '1'])
            ->assertRedirect();
        $this->assertTrue($device->fresh()->is_enabled);
    }

    public function test_editing_a_device_never_changes_its_identifier(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $device = $this->makeDevice('AC-SERVER-07');

        $this->actingAs($admin)
            ->put(route('devices.update', $device), [
                'identifier' => 'RENAMED-01',
                'name' => 'Renamed AC',
                'profile' => 'ac_temperature',
                'onewire_pin' => '4',
                'interval_seconds' => '2',
                'temp_high' => '28',
                'delta_min' => '2',
                'confirm_seconds' => '10',
                'clear_seconds' => '15',
                'online_timeout_seconds' => '90',
            ])
            ->assertRedirect(route('devices.show', $device));

        $device->refresh();
        $this->assertSame('AC-SERVER-07', $device->identifier);
        $this->assertSame('Renamed AC', $device->name);
    }

    public function test_device_status_is_offline_when_disabled_or_last_seen_is_stale(): void
    {
        $device = $this->makeDevice('AC-SERVER-03');
        $device->rule_online_timeout_seconds = 120;
        $device->forceFill(['last_seen_at' => now()]);

        $this->assertTrue($device->isOnline());

        $device->last_seen_at = now()->subSeconds(121);
        $this->assertFalse($device->isOnline());

        $device->last_seen_at = now();
        $device->is_enabled = false;
        $this->assertFalse($device->isOnline());
    }

    private function makeDevice(string $identifier): Device
    {
        return Device::query()->create([
            'identifier' => $identifier,
            'name' => $identifier,
            'device_type' => 'temperature_monitor',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
    }
}
