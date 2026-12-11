<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\UsbAgent;
use App\Services\Usb\UsbAgents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// A board still plugged in over USB shows "Sudah terdaftar" however it was
// registered, although the agent's USB snapshot (taken before) still says lobby.
class UsbRegisteredStatusTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = 'AA:BB:CC:DD:EE:07';

    private function report(UsbAgent $agent, string $code = 'ab12'): array
    {
        app(UsbAgents::class)->recordPorts($agent->identifier, json_encode(['ports' => [
            ['port' => 'COM7', 'state' => 'azra', 'job' => null,
                'hello' => ['mac' => self::MAC, 'fw' => '2.3.2', 'adopted' => false, 'configured' => true, 'device_id' => '', 'code' => $code]],
        ]]));

        return $agent->fresh()->portList()[0];
    }

    private function agent(): UsbAgent
    {
        return UsbAgent::query()->create(['identifier' => 'agent-test01', 'name' => 'PC', 'token_hash' => hash('sha256', 't')]);
    }

    private function device(\DateTimeInterface $adoptedAt, ?string $mac = self::MAC): Device
    {
        $device = Device::query()->create(['identifier' => 'dev-ab12', 'name' => 'Ruang Server', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['mac_address' => $mac, 'adopted_at' => $adoptedAt])->save();

        return $device;
    }

    public function test_board_registered_after_the_usb_snapshot_shows_as_registered(): void
    {
        $agent = $this->agent();
        $this->travel(-2)->minutes();
        $port = $this->report($agent);
        $this->travelBack();
        $device = $this->device(now());

        $info = app(UsbAgents::class)->describe($port, $agent);
        $this->assertSame('adopted', $info['kind']);
        $this->assertTrue($info['device']->is($device));
        $this->assertNull($info['pending']);
        $this->assertTrue($info['needs_confirm']);
    }

    public function test_page_hides_a_board_registered_after_the_snapshot(): void
    {
        $agent = $this->agent();
        $this->travel(-2)->minutes();
        $this->report($agent);
        $this->travelBack();
        $agent->forceFill(['online' => true])->save();
        $this->device(now());
        $admin = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('usb.index'))->assertOk()
            ->assertSee('1 papan terdaftar disembunyikan')->assertSee('Ruang Server')
            ->assertDontSee('Menunggu pendaftaran')->assertDontSee('<table class="table-ops">', false);
    }

    public function test_repeated_identical_reports_keep_the_snapshot_time(): void
    {
        $agent = $this->agent();
        $this->travel(-2)->minutes();
        $first = $this->report($agent);
        $this->travelBack();
        $this->device(now()->subMinute());
        $again = $this->report($agent);

        $this->assertSame($first['hello']['seen_at'], $again['hello']['seen_at']);
        $this->assertSame('adopted', app(UsbAgents::class)->describe($again, $agent)['kind']);
    }

    public function test_device_registered_before_the_board_was_reinstalled_is_not_shown(): void
    {
        $agent = $this->agent();
        $this->device(now()->subHour());
        $port = $this->report($agent, 'cd34');

        $this->assertSame('lobby', app(UsbAgents::class)->describe($port, $agent)['kind']);
    }

    public function test_newer_lobby_entry_of_the_same_board_wins(): void
    {
        $agent = $this->agent();
        $this->travel(-5)->minutes();
        $port = $this->report($agent);
        $this->travelBack();
        $this->device(now()->subMinutes(3));
        PendingDevice::query()->create([
            'claim' => str_repeat('a', 28).'ab12', 'mac_address' => self::MAC, 'code' => 'AB12',
            'hardware' => [], 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        $this->assertSame('lobby', app(UsbAgents::class)->describe($port, $agent)['kind']);
    }

    public function test_other_board_is_not_affected(): void
    {
        $agent = $this->agent();
        $this->travel(-2)->minutes();
        $port = $this->report($agent);
        $this->travelBack();
        $this->device(now(), 'AA:BB:CC:DD:EE:99');

        $this->assertSame('lobby', app(UsbAgents::class)->describe($port, $agent)['kind']);
    }
}
