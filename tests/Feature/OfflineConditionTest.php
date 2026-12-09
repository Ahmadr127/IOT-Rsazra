<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\ListenerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

// "Kondisi ruangan" is about the room (sensor readings), not the device. While
// the device is not sending, the page shows it only as the last known condition.
class OfflineConditionTest extends TestCase
{
    use RefreshDatabase;

    public function test_online_device_shows_the_current_condition_as_a_solid_badge(): void
    {
        $device = $this->makeDevice('dev-a', 'NORMAL', now());

        foreach ($this->pages($device) as $page) {
            $this->asViewer()->get($page)->assertOk()
                ->assertSee('Kondisi ruangan')
                ->assertSee('class="status status-normal" data-live="dev-a" data-field="state" data-state="NORMAL"', false)
                ->assertDontSee('Terakhir: NORMAL');
        }
    }

    public function test_offline_device_shows_the_last_known_condition_with_its_time(): void
    {
        $this->travelTo(now()->setTime(14, 20, 5));
        $device = $this->makeDevice('dev-a', 'NORMAL', now());
        $device->forceFill(['connection_status' => 'offline'])->save();
        $this->travel(5)->minutes();

        $time = 'pukul '.Carbon::parse($device->live_at)->inDisplayTz()->format('H:i');
        foreach ($this->pages($device) as $page) {
            $this->asViewer()->get($page)->assertOk()
                ->assertSee('OFFLINE')
                ->assertSee('class="status-last status-last-normal">Terakhir: NORMAL', false)
                ->assertSee($time)
                ->assertSee('data-state="last"', false)
                ->assertDontSee('class="status status-normal"', false);
        }
    }

    public function test_device_that_timed_out_also_shows_the_last_known_condition(): void
    {
        $device = $this->makeDevice('dev-a', 'NORMAL', now());
        $this->travel(10)->minutes(); // past the 120 s online timeout

        $this->asViewer()->get(route('dashboard'))->assertOk()
            ->assertSee('Terakhir: NORMAL');
    }

    public function test_alarm_and_sensor_fault_before_offline_keep_their_colour(): void
    {
        $alarm = $this->makeDevice('dev-a', 'ALARM', now()->subMinutes(10));
        $fault = $this->makeDevice('dev-b', 'SENSOR_FAULT', now()->subMinutes(10));

        $this->asViewer()->get(route('dashboard'))->assertOk()
            ->assertSee('class="status-last status-last-alarm">Terakhir: ALARM', false)
            ->assertSee('class="status-last status-last-sensor_fault">Terakhir: SENSOR_FAULT', false);
    }

    public function test_last_condition_from_another_day_shows_the_date(): void
    {
        $device = $this->makeDevice('dev-a', 'NORMAL', now()->subDays(2));

        $this->asViewer()->get(route('devices.show', $device))->assertOk()
            ->assertSee('Terakhir: NORMAL')
            ->assertSee(Carbon::parse($device->live_at)->inDisplayTz()->format('d/m/Y H:i'));
    }

    public function test_device_without_any_reading_says_no_data_yet(): void
    {
        $device = $this->makeDevice('dev-a', null, null);

        foreach ($this->pages($device) as $page) {
            $this->asViewer()->get($page)->assertOk()->assertSee('Belum ada data');
        }
    }

    public function test_unknown_status_while_the_listener_is_down_shows_the_last_known_condition(): void
    {
        $this->travelTo(now()->startOfMinute());
        ListenerHealth::connected();
        $device = $this->makeDevice('dev-a', 'NORMAL', now());
        $this->travel(10)->minutes();

        $this->asViewer()->get(route('dashboard'))->assertOk()
            ->assertSee('TIDAK DIKETAHUI')
            ->assertSee('Terakhir: NORMAL');
    }

    /** @return list<string> dashboard, device list, device detail */
    private function pages(Device $device): array
    {
        return [route('dashboard'), route('devices.index'), route('devices.show', $device)];
    }

    private function asViewer(): static
    {
        return $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]));
    }

    private function makeDevice(string $identifier, ?string $state, ?Carbon $at): Device
    {
        $device = Device::query()->create([
            'identifier' => $identifier,
            'name' => $identifier,
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
        $device->channels()->create(['key' => 'in', 'label' => 'S1', 'type' => 'analog', 'unit' => 'bar', 'settings' => []]);
        $device->forceFill([
            'live_state' => $state,
            'live_at' => $at,
            'last_seen_at' => $at,
            'connection_status' => $at ? 'online' : null,
        ])->save();

        return $device->fresh();
    }
}
