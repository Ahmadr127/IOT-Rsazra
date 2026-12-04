<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\DeviceIngest;
use App\Services\ReadingSummaries;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Devices send only temperatures; the server decides NORMAL / ALARM /
// SENSOR_FAULT with the Settings page rules (defaults: limit 30 °C, ΔT 3 °C,
// 5 s to confirm ALARM, 5 s to confirm NORMAL).
class ServerSideConditionTest extends TestCase
{
    use RefreshDatabase;

    private function device(): Device
    {
        return Device::query()->create([
            'identifier' => 'AC-SERVER-01', 'name' => 'AC', 'device_type' => 'temperature_monitor',
            'is_enabled' => true, 'api_token_hash' => hash('sha256', 'x'),
        ]);
    }

    private function read(Device $device, ?float $in, ?float $out): string
    {
        app(DeviceIngest::class)->recordReading($device, ['temperature_in' => $in, 'temperature_out' => $out]);

        return (string) $device->fresh()->live_state;
    }

    public function test_alarm_only_after_it_holds_for_the_confirmation_time_then_back_to_normal(): void
    {
        $device = $this->device();
        $this->travelTo(now()->startOfMinute());

        $this->assertSame('NORMAL', $this->read($device, 24.0, 18.0));   // first reading: normal at once
        $this->assertSame(0, $device->events()->count());                // ...without an event

        $this->travel(2)->seconds();
        $this->assertSame('NORMAL', $this->read($device, 24.0, 22.5));   // ΔT 1.5 < 3: abnormal starts
        $this->travel(2)->seconds();
        $this->assertSame('NORMAL', $this->read($device, 24.0, 22.5));   // held 2 s
        $this->travel(4)->seconds();
        $this->assertSame('ALARM', $this->read($device, 24.0, 22.5));    // held 6 s ≥ 5 s

        $alarm = $device->events()->sole();
        $this->assertSame('ALARM', $alarm->event_type);
        $this->assertStringContainsString('ΔT 1.5', $alarm->details);

        $this->travel(2)->seconds();
        $this->assertSame('ALARM', $this->read($device, 24.0, 18.0));    // normal starts
        $this->travel(6)->seconds();
        $this->assertSame('NORMAL', $this->read($device, 24.0, 18.0));
        $this->assertSame(['ALARM', 'NORMAL'], $device->events()->orderBy('id')->pluck('event_type')->all());
    }

    public function test_a_short_spike_does_not_raise_an_alarm(): void
    {
        $device = $this->device();
        $this->travelTo(now()->startOfMinute());
        $this->read($device, 24.0, 18.0);
        $this->travel(2)->seconds();
        $this->read($device, 35.0, 18.0);                                  // one hot reading
        $this->travel(2)->seconds();
        $this->assertSame('NORMAL', $this->read($device, 24.0, 18.0));
        $this->travel(10)->seconds();
        $this->assertSame('NORMAL', $this->read($device, 24.0, 18.0));
        $this->assertSame(0, $device->events()->count());
    }

    public function test_missing_sensor_becomes_sensor_fault_and_uses_the_settings_page_rules(): void
    {
        app(Settings::class)->save(['confirm_seconds' => 3]);
        $device = $this->device();
        $this->travelTo(now()->startOfMinute());
        $this->read($device, 24.0, 18.0);

        $this->travel(2)->seconds();
        $this->assertSame('NORMAL', $this->read($device, null, 18.0));
        $this->travel(2)->seconds();
        $this->assertSame('NORMAL', $this->read($device, null, 18.0));
        $this->travel(2)->seconds();
        $this->assertSame('SENSOR_FAULT', $this->read($device, null, 18.0));
        $this->assertSame('Sensor INLET tidak terbaca', $device->events()->sole()->details);
    }

    public function test_hourly_summaries_are_built_and_shown_on_the_device_page(): void
    {
        $device = $this->device();
        $hour = now()->subHours(2)->startOfHour();
        foreach ([[24.0, 18.0], [26.0, 20.0]] as $i => [$in, $out]) {
            $device->readings()->create([
                'state' => 'NORMAL', 'temperature_in' => $in, 'temperature_out' => $out,
                'delta' => $in - $out, 'recorded_at' => $hour->copy()->addMinutes(10 * $i),
            ]);
        }

        app(ReadingSummaries::class)->run();
        app(ReadingSummaries::class)->run();  // re-running does not duplicate

        $row = DB::table('device_reading_hourly')->where('device_id', $device->id)->sole();
        $this->assertEquals(25.0, $row->temp_in_avg);
        $this->assertEquals(26.0, $row->temp_in_max);
        $this->assertSame(2, (int) $row->samples);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Riwayat suhu')
            ->assertSee('"in_avg":[25', false);
    }
}
