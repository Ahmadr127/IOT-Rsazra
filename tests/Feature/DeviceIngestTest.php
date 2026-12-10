<?php

namespace Tests\Feature;

use App\Events\DeviceUpdated;
use App\Models\Device;
use App\Models\User;
use App\Services\DeviceIngest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

// Readings arrive over MQTT (mqtt:listen) and go through DeviceIngest.
class DeviceIngestTest extends TestCase
{
    use RefreshDatabase;

    public function test_reading_is_stored_broadcast_and_shown_as_current(): void
    {
        Event::fake([DeviceUpdated::class]);
        $device = $this->makeDevice('AC-SERVER-01');

        $this->read($device, 24.25, 18.5);
        // A second reading within the history interval updates the live view only.
        $this->read($device, 24.25, 18.5);

        $this->assertSame(1, $device->readings()->count());
        Event::assertDispatched(DeviceUpdated::class, fn ($e) => $e->identifier === 'AC-SERVER-01'
            && $e->kind === 'reading' && $e->live['ch_in'] === 24.25);
        $current = $device->fresh()->currentCondition();
        $this->assertSame('NORMAL', $current['state']);
        $this->assertEquals(24.25, $device->channels()->where('key', 'in')->value('live_value'));
        $this->assertTrue($device->fresh()->isOnline());

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('24.25')
            ->assertSee('private-devices');
    }

    public function test_reading_rules_accept_null_and_reject_bad_values(): void
    {
        $this->assertTrue(Validator::make(['temperature_in' => null, 'temperature_out' => 18], DeviceIngest::readingRules())->passes());
        $this->assertTrue(Validator::make(['temperature_in' => 'hot', 'temperature_out' => 18], DeviceIngest::readingRules())->fails());
        $this->assertTrue(Validator::make(['temperature_in' => 200, 'temperature_out' => 18], DeviceIngest::readingRules())->fails());
        $this->assertTrue(Validator::make(['temperature_in' => 20], DeviceIngest::readingRules())->fails());
    }

    public function test_device_page_shows_latest_condition_and_events(): void
    {
        $device = $this->makeDevice('AC-SERVER-01');
        $this->raiseAlarm($device);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Riwayat event')
            ->assertSee('31.50')
            ->assertSee('ALARM');
    }

    public function test_background_refresh_of_device_page_skips_history(): void
    {
        $device = $this->makeDevice('AC-SERVER-01');
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('devices.show', $device))
            ->assertOk()->assertViewHas('history', fn ($h) => isset($h['24h']));
        $this->actingAs($viewer)->withHeaders(['X-Live-Refresh' => '1'])->get(route('devices.show', $device))
            ->assertOk()->assertViewHas('history', []);
    }

    public function test_dashboard_shows_real_device_data(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Belum ada perangkat');

        $device = $this->makeDevice('AC-SERVER-01');
        $this->raiseAlarm($device);

        $this->actingAs($viewer)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('AC-SERVER-01')
            ->assertSee('31.5')
            ->assertSee('ONLINE')
            ->assertSee('id="ops-sensors"', false)
            ->assertSee('sensor-wall', false)
            // The live "Tren" chart is gone from the Dashboard.
            ->assertDontSee('tempChart')
            ->assertDontSee('id="chart-data"', false)
            ->assertSee('live-refresh:swapped');
    }

    public function test_mqtt_last_will_marks_device_offline_at_once_and_reading_brings_it_back(): void
    {
        $device = $this->makeDevice('AC-SERVER-01');
        $ingest = app(DeviceIngest::class);

        $ingest->recordConnection($device, true);
        $this->assertTrue($device->fresh()->isOnline());

        $ingest->recordConnection($device->fresh(), false);
        $this->assertFalse($device->fresh()->isOnline());

        $this->read($device->fresh(), 24.0, 18.0);
        $this->assertTrue($device->fresh()->isOnline());
        $this->assertEquals(24.0, $device->channels()->where('key', 'in')->value('live_value'));
    }

    public function test_broadcast_auth_route_accepts_signed_in_viewer(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)
            ->post('/broadcasting/auth', ['channel_name' => 'private-devices', 'socket_id' => '1234.5678'])
            ->assertOk();
    }

    private function read(Device $device, ?float $in, ?float $out): void
    {
        app(DeviceIngest::class)->recordReading($device, ['temperature_in' => $in, 'temperature_out' => $out]);
    }

    // Inlet 31.5 °C is above its 30 °C limit; held past the 5 s confirmation.
    private function raiseAlarm(Device $device): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->read($device, 24.0, 18.0);
        $this->travel(1)->seconds();
        $this->read($device->fresh(), 31.5, 25.0);
        $this->travel(6)->seconds();
        $this->read($device->fresh(), 31.5, 25.0);
        $this->assertSame('ALARM', $device->fresh()->live_state);
    }

    private function makeDevice(string $identifier): Device
    {
        $device = Device::query()->create([
            'identifier' => $identifier,
            'name' => $identifier,
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
        $device->channels()->create(['key' => 'in', 'label' => 'INLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => null], 'rule_max' => 30]);
        $device->channels()->create(['key' => 'out', 'label' => 'OUTLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => null], 'position' => 1]);

        return $device->load('channels');
    }
}
