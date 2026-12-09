<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\DeviceIngest;
use App\Services\ListenerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Why a device went offline (firmware 2.3.0 reports boot reason, uptime and
// Wi-Fi signal), and the chart line never breaking.
class ConnectionDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_board_that_kept_running_was_a_network_outage(): void
    {
        $device = $this->makeDevice('dev-a');
        $this->travelTo(now()->startOfMinute());
        $this->read($device);
        $this->travel(10)->minutes();

        // Back after 10 minutes, running for an hour: only the connection dropped.
        $this->read($device->fresh());
        $this->assertSame('pending', $device->fresh()->outage_cause);
        $this->info($device->fresh(), uptime: 3600, boot: 'power_on');

        $device->refresh();
        $this->assertSame('network', $device->outage_cause);
        $this->assertSame(-81, $device->wifi_rssi);
        $this->assertSame('Kantor', $device->wifi_ssid);
    }

    public function test_board_that_restarted_shows_its_start_reason(): void
    {
        $device = $this->makeDevice('dev-a');
        $this->travelTo(now()->startOfMinute());
        $this->read($device);
        $this->travel(10)->minutes();
        $this->read($device->fresh());
        $this->info($device->fresh(), uptime: 20, boot: 'power_on');
        $this->assertSame('power', $device->fresh()->outage_cause);

        $this->travel(10)->minutes();
        $this->read($device->fresh());
        $this->info($device->fresh(), uptime: 15, boot: 'brownout');
        $this->assertSame('brownout', $device->fresh()->outage_cause);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Daya drop (tegangan listrik turun)')
            ->assertSee('-81 dBm');
    }

    public function test_old_firmware_gives_an_unknown_cause(): void
    {
        $device = $this->makeDevice('dev-a');
        $this->read($device);
        $this->travel(10)->minutes();
        $this->read($device->fresh());
        app(DeviceAdoption::class)->recordInfo($device->fresh(), json_encode(['mac' => 'AA:BB:CC:DD:EE:01', 'fw' => '2.2.0', 'cfg' => 0, 'probes' => []]));
        $this->assertSame('unknown', $device->fresh()->outage_cause);
    }

    public function test_short_silence_is_not_an_outage(): void
    {
        $device = $this->makeDevice('dev-a');
        $this->read($device);
        $this->travel(30)->seconds();
        $this->read($device->fresh());
        $this->assertNull($device->fresh()->outage_cause);
    }

    public function test_listener_down_is_blamed_on_the_server_not_the_devices(): void
    {
        $device = $this->makeDevice('dev-a');
        $this->travelTo(now()->startOfMinute());
        ListenerHealth::connected();
        $this->read($device);

        // The listener stops right after; the page says so instead of OFFLINE.
        $this->travel(10)->minutes();
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $this->actingAs($viewer)->get(route('dashboard'))
            ->assertOk()->assertSee('Server penerima data mati')->assertSee('TIDAK DIKETAHUI');

        // It comes back: the device's gap was the server's.
        ListenerHealth::connected();
        $this->read($device->fresh());
        $this->assertSame('server', $device->fresh()->outage_cause);
    }

    public function test_devices_on_the_same_wifi_dropping_together_hint_at_the_network(): void
    {
        $a = $this->makeDevice('dev-a');
        $b = $this->makeDevice('dev-b');
        $a->forceFill(['wifi_ssid' => 'Kantor'])->save();
        $b->forceFill(['wifi_ssid' => 'Kantor'])->save();
        $this->read($a->fresh());
        $this->read($b->fresh());
        $this->travel(10)->minutes();

        $this->assertSame('network', $a->fresh()->offlineHint()['cause']);
        $this->assertSame('OFFLINE', strtoupper($a->fresh()->connectionState()));
    }

    public function test_lone_offline_device_waits_for_its_report(): void
    {
        $a = $this->makeDevice('dev-a');
        $this->read($a);
        $this->travel(10)->minutes();
        $this->assertSame('waiting', $a->fresh()->offlineHint()['cause']);
    }

    public function test_dashboard_chart_has_no_empty_points_while_the_device_is_offline(): void
    {
        $device = $this->makeDevice('dev-a');
        $this->travelTo(now()->startOfMinute());
        $this->read($device, 20.0);
        $this->travel(40)->seconds();
        $this->read($device->fresh(), 21.0);
        $this->travel(5)->minutes();

        $response = $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))->get(route('dashboard'))->assertOk();
        $chart = $response->viewData('chart');
        $data = collect($chart['series'][0]['data']);
        // The line ends at the last reading: no empty points up to now.
        $this->assertSame([20.0, 21.0], $data->pluck(1)->all());
    }

    public function test_dashboard_chart_points_carry_their_own_time(): void
    {
        $device = $this->makeDevice('dev-a');
        $start = now()->startOfMinute();
        $this->travelTo($start);
        $this->read($device, 20.0);
        // Silent for 4 minutes, then back: the gap is kept on the time axis.
        $this->travel(4)->minutes();
        $this->read($device->fresh(), 21.0);

        $chart = $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('dashboard'))->assertOk()->viewData('chart');

        $this->assertSame([
            [$start->getTimestamp() * 1000, 20.0],
            [$start->copy()->addMinutes(4)->getTimestamp() * 1000, 21.0],
        ], $chart['series'][0]['data']->all());
        $this->assertSame(30 * 60 * 1000, $chart['windowMs']);
        $this->assertSame(now()->getTimestamp() * 1000, $chart['now']);
        $this->assertSame(2, $chart['points']);
    }

    private function read(Device $device, float $value = 22.0): void
    {
        app(DeviceIngest::class)->recordReading($device, ['r' => [['k' => 'in', 'v' => $value]], 'rssi' => -60]);
    }

    private function info(Device $device, int $uptime, string $boot): void
    {
        app(DeviceAdoption::class)->recordInfo($device, json_encode([
            'mac' => sprintf('AA:BB:CC:DD:EE:%02X', $device->id % 256), 'fw' => '2.3.0', 'cfg' => 0, 'probes' => [],
            'boot' => $boot, 'uptime' => $uptime, 'rssi' => -81, 'ssid' => 'Kantor',
        ]));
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
        $device->channels()->create(['key' => 'in', 'label' => 'S1', 'type' => 'analog', 'unit' => 'bar', 'settings' => []]);

        return $device->load('channels');
    }
}
