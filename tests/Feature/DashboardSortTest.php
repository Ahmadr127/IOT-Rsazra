<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Dashboard sensor wall: ALARM first, then SENSOR_FAULT, OFFLINE, NORMAL;
// summary tiles filter the wall or scroll to a panel.
class DashboardSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_wall_puts_alarm_first_then_fault_offline_normal_stable_within_group(): void
    {
        // Device names sort A..E, the opposite of urgency.
        $this->device('A Normal', ['SENSOR-N1' => 22.0], online: true);
        $this->device('B Offline', ['SENSOR-O1' => 22.0], online: false);
        $this->device('C Campur', ['SENSOR-F1' => null, 'SENSOR-A2' => 30.0, 'SENSOR-N2' => 21.0], online: true);
        $this->device('D Fault', ['SENSOR-F2' => null], online: true);
        $this->device('E Alarm', ['SENSOR-A3' => 31.0], online: true);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['data-sensor-wall', 'SENSOR-A2', 'SENSOR-A3', 'SENSOR-F1', 'SENSOR-F2', 'SENSOR-O1', 'SENSOR-N1', 'SENSOR-N2', 'id="ops-devices"'], false)
            ->assertSee('data-order=', false);
    }

    public function test_summary_tiles_filter_the_wall_or_jump_to_a_panel(): void
    {
        $this->device('Ruang Server', ['INLET' => 31.0], online: true);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('dashboard'))->assertOk()
            ->assertSee('data-wall-filter="ALARM"', false)
            ->assertSee('data-wall-filter="SENSOR_FAULT"', false)
            ->assertSee('data-jump="ops-devices"', false)
            ->assertSee('data-jump="ops-events"', false)
            ->assertSee('Tampilkan semua');
    }

    /** @param array<string, float|null> $sensors label => live value (limit: ALARM above 26) */
    private function device(string $name, array $sensors, bool $online): Device
    {
        $device = Device::query()->create([
            'identifier' => 'dev-'.substr(md5($name), 0, 6),
            'name' => $name,
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
        $i = 0;
        foreach ($sensors as $label => $value) {
            $i++;
            $device->channels()->create([
                'key' => 'ch'.$i, 'label' => $label, 'type' => 'ds18b20', 'unit' => '°C', 'position' => $i,
                'settings' => ['rom' => sprintf('28FF%012d', $i)], 'rule_max' => 26,
            ])->forceFill(['live_value' => $value, 'live_at' => now()])->save();
        }
        $device->forceFill($online
            ? ['connection_status' => 'online', 'last_seen_at' => now()]
            : ['connection_status' => 'offline', 'last_seen_at' => now()->subHour()])->save();

        return $device->fresh();
    }
}
