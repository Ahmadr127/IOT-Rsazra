<?php

namespace Tests\Feature;

use App\Events\DeviceUpdated;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class DeviceEventApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_event_is_stored_and_marks_device_seen(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));

        $this->sendEvent($device->identifier, $token, $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.device_id', 'AC-SERVER-01')
            ->assertJsonPath('data.event_type', 'ALARM')
            ->assertDontSee($token);

        $event = $device->events()->sole();
        $this->assertSame('ALARM', $event->state);
        $this->assertSame(31.5, $event->temperature_in);
        $this->assertSame('dT terlalu kecil', $event->details);
        $this->assertTrue($device->fresh()->isOnline());
    }

    public function test_invalid_temperatures_may_be_null(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));

        $this->sendEvent($device->identifier, $token, $this->payload([
            'event_type' => 'SENSOR_FAULT',
            'state' => 'SENSOR_FAULT',
            'temperature_in' => null,
            'delta' => null,
        ]))->assertCreated();

        $this->assertNull($device->events()->sole()->temperature_in);
    }

    public function test_unknown_event_type_is_rejected(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));

        $this->sendEvent($device->identifier, $token, $this->payload(['event_type' => 'REBOOT']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('event_type');

        $this->assertSame(0, $device->events()->count());
        $this->assertNull($device->fresh()->last_seen_at);
    }

    public function test_device_authentication_is_enforced(): void
    {
        $token = bin2hex(random_bytes(32));
        $disabled = $this->makeDevice('AC-SERVER-02', hash('sha256', $token), false);

        $this->sendEvent('UNKNOWN', $token, $this->payload())->assertNotFound();
        $this->sendEvent($disabled->identifier, bin2hex(random_bytes(32)), $this->payload())->assertUnauthorized();
        $this->sendEvent($disabled->identifier, $token, $this->payload())->assertForbidden();

        $this->assertSame(0, $disabled->events()->count());
    }

    public function test_device_page_shows_latest_condition_and_history(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));
        $this->sendEvent($device->identifier, $token, $this->payload())->assertCreated();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Riwayat event')
            ->assertSee('31.50')
            ->assertSee('dT terlalu kecil');
    }

    public function test_dashboard_shows_real_device_data_instead_of_sample(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Belum ada perangkat')
            ->assertDontSee('esp32-sr01');

        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));
        $this->sendEvent($device->identifier, $token, $this->payload())->assertCreated();

        $this->actingAs($viewer)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('AC-SERVER-01')
            ->assertSee('31.5')
            ->assertSee('ONLINE')
            ->assertSee('tempChart')
            ->assertSee('id="chart-data"', false)
            ->assertSee('live-refresh:swapped')
            ->assertDontSee('Contoh data');
    }

    public function test_telemetry_reading_is_stored_broadcast_and_shown_as_current(): void
    {
        Event::fake([DeviceUpdated::class]);
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));
        $this->sendEvent($device->identifier, $token, $this->payload())->assertCreated();

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson(route('api.devices.telemetry.store', $device->identifier), [
                'state' => 'NORMAL',
                'temperature_in' => 24.25,
                'temperature_out' => 18.5,
                'delta' => 5.75,
            ])
            ->assertCreated();

        // A second reading within the history interval updates the live view only.
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson(route('api.devices.telemetry.store', $device->identifier), [
                'state' => 'NORMAL',
                'temperature_in' => 24.25,
                'temperature_out' => 18.5,
                'delta' => 5.75,
            ])
            ->assertCreated();

        $this->assertSame(1, $device->readings()->count());
        Event::assertDispatched(DeviceUpdated::class, fn ($e) => $e->identifier === 'AC-SERVER-01'
            && $e->kind === 'reading' && $e->live['temperature_in'] === 24.25);
        $current = $device->fresh()->currentCondition();
        $this->assertSame('NORMAL', $current['state']);
        $this->assertSame(24.25, $current['temperature_in']);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('24.3')
            ->assertSee('private-devices');
    }

    public function test_telemetry_rejects_bad_payload_and_requires_auth(): void
    {
        $token = bin2hex(random_bytes(32));
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', $token));
        $url = route('api.devices.telemetry.store', $device->identifier);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson($url, ['temperature_in' => 'hot', 'temperature_out' => 18])
            ->assertUnprocessable();
        $this->withHeaders(['Authorization' => 'Bearer '.bin2hex(random_bytes(32))])
            ->postJson($url, ['state' => 'NORMAL', 'temperature_in' => 20, 'temperature_out' => 18, 'delta' => 2])
            ->assertUnauthorized();

        $this->assertSame(0, $device->readings()->count());
    }

    public function test_mqtt_last_will_marks_device_offline_at_once_and_reading_brings_it_back(): void
    {
        $device = $this->makeDevice('AC-SERVER-01', hash('sha256', bin2hex(random_bytes(32))));
        $ingest = app(\App\Services\DeviceIngest::class);

        $ingest->recordConnection($device, true);
        $this->assertTrue($device->fresh()->isOnline());

        $ingest->recordConnection($device->fresh(), false);
        $this->assertFalse($device->fresh()->isOnline());

        $ingest->recordReading($device->fresh(), ['state' => 'NORMAL', 'temperature_in' => 24.0, 'temperature_out' => 18.0, 'delta' => 6.0]);
        $this->assertTrue($device->fresh()->isOnline());
        $this->assertSame(24.0, $device->fresh()->live_temperature_in);
    }

    public function test_broadcast_auth_route_accepts_signed_in_viewer(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)
            ->post('/broadcasting/auth', ['channel_name' => 'private-devices', 'socket_id' => '1234.5678'])
            ->assertOk();
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'event_type' => 'ALARM',
            'state' => 'ALARM',
            'temperature_in' => 31.5,
            'temperature_out' => 29.25,
            'delta' => 2.25,
            'details' => 'dT terlalu kecil',
        ];
    }

    private function sendEvent(string $identifier, string $token, array $payload)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson(route('api.devices.events.store', $identifier), $payload);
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
