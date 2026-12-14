<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceEvent;
use App\Models\User;
use App\Services\DeviceIngest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// ALARM banner on every page, "Sudah ditangani" and who may press it.
class AlarmBannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_banner_shows_on_every_page_with_device_sensor_and_value(): void
    {
        $device = $this->alarmingDevice('dev-a', 'Ruang Server');

        foreach ([route('dashboard'), route('devices.index'), route('devices.show', $device), route('profile.edit')] as $page) {
            $this->actingAs($this->user(User::ROLE_VIEWER))->get($page)->assertOk()
                ->assertSee('id="alarm-banner"', false)
                ->assertSee('data-count="1"', false)
                ->assertSee('Ruang Server')
                ->assertSee('INLET 31.20 °C');
        }
    }

    public function test_banner_is_empty_without_alarm(): void
    {
        $device = $this->alarmingDevice('dev-a', 'Ruang Server');
        $device->forceFill(['live_state' => 'NORMAL'])->save();

        $this->actingAs($this->user(User::ROLE_VIEWER))->get(route('dashboard'))->assertOk()
            ->assertSee('data-count="0"', false)
            ->assertDontSee('Sudah ditangani');
    }

    public function test_offline_device_is_not_in_the_banner(): void
    {
        $device = $this->alarmingDevice('dev-a', 'Ruang Server');
        $device->forceFill(['connection_status' => 'offline'])->save();

        $this->actingAs($this->user(User::ROLE_VIEWER))->getJson(route('alarms.banner'))->assertOk()
            ->assertJsonPath('html', fn (string $html) => str_contains($html, 'data-count="0"'));
    }

    public function test_viewer_sees_no_button_and_cannot_acknowledge(): void
    {
        $this->alarmingDevice('dev-a', 'Ruang Server');
        $event = DeviceEvent::query()->firstOrFail();
        $viewer = $this->user(User::ROLE_VIEWER);

        $this->actingAs($viewer)->get(route('dashboard'))->assertDontSee('Sudah ditangani');
        $this->actingAs($viewer)->postJson(route('alarms.acknowledge', $event))->assertForbidden();
        $this->assertNull($event->fresh()->acknowledged_at);
    }

    public function test_operator_acknowledges_and_banner_clears_for_that_alarm(): void
    {
        $device = $this->alarmingDevice('dev-a', 'Ruang Server');
        $event = DeviceEvent::query()->firstOrFail();
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR, 'full_name' => 'Budi']);

        $this->actingAs($operator)->get(route('dashboard'))->assertSee('Sudah ditangani');
        $this->actingAs($operator)->postJson(route('alarms.acknowledge', $event))->assertOk();

        $event->refresh();
        $this->assertSame($operator->id, $event->acknowledged_by);
        $this->assertSame('Budi', $event->acknowledged_by_name);
        $this->assertNotNull($event->acknowledged_at);

        $this->actingAs($operator)->get(route('dashboard'))->assertSee('data-count="0"', false);
        $this->actingAs($operator)->get(route('devices.show', $device))->assertSee('Ditangani Budi');
    }

    public function test_second_acknowledge_keeps_the_first_record(): void
    {
        $this->alarmingDevice('dev-a', 'Ruang Server');
        $event = DeviceEvent::query()->firstOrFail();
        $first = $this->user(User::ROLE_ADMIN);
        $second = $this->user(User::ROLE_OPERATOR);

        $this->actingAs($first)->postJson(route('alarms.acknowledge', $event))->assertOk();
        $this->actingAs($second)->postJson(route('alarms.acknowledge', $event))->assertOk();

        $this->assertSame($first->id, $event->fresh()->acknowledged_by);
    }

    public function test_only_alarm_events_can_be_acknowledged(): void
    {
        $device = $this->alarmingDevice('dev-a', 'Ruang Server');
        $normal = $device->events()->create(['event_type' => 'NORMAL', 'state' => 'NORMAL', 'received_at' => now()]);

        $this->actingAs($this->user(User::ROLE_ADMIN))->postJson(route('alarms.acknowledge', $normal))->assertNotFound();
    }

    public function test_plain_form_post_redirects_back(): void
    {
        $this->alarmingDevice('dev-a', 'Ruang Server');
        $event = DeviceEvent::query()->firstOrFail();

        $this->actingAs($this->user(User::ROLE_ADMIN))->from(route('devices.index'))
            ->post(route('alarms.acknowledge', $event))
            ->assertRedirect(route('devices.index'));
        $this->assertNotNull($event->fresh()->acknowledged_at);
    }

    public function test_a_new_alarm_after_acknowledging_shows_again(): void
    {
        $device = $this->device('dev-a', 'Ruang Server');
        $ingest = app(DeviceIngest::class);
        $admin = $this->user(User::ROLE_ADMIN);
        $reading = fn (float $v) => $ingest->recordReading($device->fresh(), ['r' => [['k' => 'in', 'v' => $v]]]);

        // NORMAL, then above the limit long enough to confirm ALARM.
        $reading(24);
        $reading(31.2);
        $this->travel(6)->seconds();
        $reading(31.2);
        $this->assertSame('ALARM', $device->fresh()->live_state);
        $this->actingAs($admin)->get(route('dashboard'))->assertSee('data-count="1"', false);

        $first = DeviceEvent::query()->where('event_type', 'ALARM')->firstOrFail();
        $this->actingAs($admin)->postJson(route('alarms.acknowledge', $first))->assertOk();
        $this->actingAs($admin)->get(route('dashboard'))->assertSee('data-count="0"', false);

        // Back to NORMAL, then a new ALARM.
        $reading(24);
        $this->travel(6)->seconds();
        $reading(24);
        $this->assertSame('NORMAL', $device->fresh()->live_state);
        $reading(32);
        $this->travel(6)->seconds();
        $reading(32);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertSee('data-count="1"', false)
            ->assertSee('INLET 32.00 °C');
        $this->assertSame(2, DeviceEvent::query()->where('event_type', 'ALARM')->count());
    }

    public function test_banner_endpoint_needs_login(): void
    {
        $this->getJson(route('alarms.banner'))->assertUnauthorized();
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function device(string $identifier, string $name): Device
    {
        $device = Device::query()->create([
            'identifier' => $identifier,
            'name' => $name,
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
        $device->channels()->create([
            'key' => 'in', 'label' => 'INLET', 'type' => 'ds18b20', 'unit' => '°C',
            'settings' => ['rom' => '28FF000000000001'], 'rule_max' => 26,
        ]);
        $device->forceFill(['connection_status' => 'online', 'last_seen_at' => now()])->save();

        return $device->fresh();
    }

    private function alarmingDevice(string $identifier, string $name): Device
    {
        $device = $this->device($identifier, $name);
        $device->forceFill(['live_state' => 'ALARM', 'live_at' => now()])->save();
        $device->channels()->update(['live_value' => 31.2, 'live_at' => now()]);
        $device->events()->create([
            'event_type' => 'ALARM', 'state' => 'ALARM', 'details' => 'INLET 31.20 °C di atas maksimum 26.00 °C',
            'values' => ['in' => 31.2], 'received_at' => now(),
        ]);

        return $device->fresh();
    }
}
