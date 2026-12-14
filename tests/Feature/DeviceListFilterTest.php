<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Perangkat page: search box + Lokasi/status filters run in the browser over
// every row, so the server renders all devices with the data the filter needs.
class DeviceListFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_rows_carry_search_location_and_status_for_the_filter(): void
    {
        $this->device('dev-aa01', 'Ruang Server', 'Gedung A', online: true, state: 'ALARM');
        $this->device('dev-bb02', 'Gudang Obat', 'Gedung B', online: false, state: 'NORMAL');

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.index'))->assertOk()
            ->assertSee('id="device-filter"', false)
            ->assertSee('data-search="ruang server gedung a dev-aa01"', false)
            ->assertSee('data-status="ALARM"', false)
            // Not sending = OFFLINE, whatever the last condition was.
            ->assertSee('data-status="OFFLINE"', false)
            ->assertSeeInOrder(['Semua lokasi', '<option value="Gedung A"', '<option value="Gedung B"'], false)
            ->assertSee('Tidak ada perangkat yang cocok.');
    }

    public function test_all_devices_are_on_one_page_so_search_finds_every_one(): void
    {
        foreach (range(1, 20) as $i) {
            $this->device(sprintf('dev-%04d', $i), sprintf('Perangkat %02d', $i), null, online: true, state: 'NORMAL');
        }

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.index'))->assertOk()
            ->assertSee('20 perangkat terdaftar')
            ->assertSee('Perangkat 20');
    }

    public function test_filter_values_from_the_url_are_preselected(): void
    {
        $this->device('dev-aa01', 'Ruang Server', 'Gedung A', online: true, state: 'NORMAL');

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.index', ['q' => 'server', 'lokasi' => 'Gedung A', 'status' => 'ALARM']))->assertOk()
            ->assertSee('name="q" value="server"', false)
            ->assertSee('<option value="Gedung A" selected', false)
            ->assertSee('<option value="ALARM" selected', false);
    }

    private function device(string $identifier, string $name, ?string $location, bool $online, string $state): Device
    {
        $device = Device::query()->create([
            'identifier' => $identifier,
            'name' => $name,
            'location' => $location,
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
        $device->forceFill(['live_state' => $state, 'live_at' => now()] + ($online
            ? ['connection_status' => 'online', 'last_seen_at' => now()]
            : ['connection_status' => 'offline', 'last_seen_at' => now()->subHour()]))->save();

        return $device->fresh();
    }
}
