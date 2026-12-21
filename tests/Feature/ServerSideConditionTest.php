<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\DeviceIngest;
use App\Services\ReadingSummaries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Devices send only values; the server decides NORMAL / ALARM / SENSOR_FAULT
// from each sensor's own limits and the device's own timers (starting values:
// 5 s to confirm ALARM, 5 s to confirm NORMAL).
class ServerSideConditionTest extends TestCase
{
    use RefreshDatabase;

    /** Two temperature sensors "in" (ALARM above $max) and "out", read in the firmware 1.x format. */
    private function device(string $identifier = 'AC-SERVER-01', float $max = 30.0): Device
    {
        $device = Device::query()->create([
            'identifier' => $identifier, 'name' => 'AC '.$identifier, 'device_type' => 'sensors',
            'is_enabled' => true, 'api_token_hash' => hash('sha256', $identifier),
        ]);
        $device->channels()->create(['key' => 'in', 'label' => 'INLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => null], 'rule_max' => $max]);
        $device->channels()->create(['key' => 'out', 'label' => 'OUTLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => null], 'position' => 1]);

        return $device->load('channels');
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
        $this->assertSame('NORMAL', $this->read($device, 31.5, 22.5));   // above 30: abnormal starts
        $this->travel(2)->seconds();
        $this->assertSame('NORMAL', $this->read($device, 31.5, 22.5));   // held 2 s
        $this->travel(4)->seconds();
        $this->assertSame('ALARM', $this->read($device, 31.5, 22.5));    // held 6 s ≥ 5 s

        $alarm = $device->events()->sole();
        $this->assertSame('ALARM', $alarm->event_type);
        $this->assertSame('INLET 31.50 °C di atas maksimum 30.00 °C', $alarm->details);
        $this->assertSame(['in' => 31.5, 'out' => 22.5], $alarm->values);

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

    public function test_missing_sensor_becomes_sensor_fault_after_the_devices_confirmation_time(): void
    {
        $device = $this->device();
        $device->update(['rule_confirm_seconds' => 3]);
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

    public function test_each_device_uses_only_its_own_rules(): void
    {
        $cold = $this->device();
        $other = $this->device('AC-SERVER-02');
        $this->assertSame(Device::STARTING_RULES, $other->fresh()->rules());
        $suhu = \App\Models\SensorType::defaultTemperature();

        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);
        $this->actingAs($operator)->put(route('devices.update', $cold), [
            'name' => 'AC', 'is_enabled' => '1', 'onewire_pin' => '4',
            'location' => 'Ruang uji', 'interval_seconds' => '2', 'confirm_seconds' => '2', 'clear_seconds' => '5', 'online_timeout_seconds' => '120',
            'channels' => [
                ['key' => 'in', 'sensor_type_id' => $suhu->id, 'label' => 'INLET', 'unit' => '°C', 'rom' => '', 'rule_min' => '', 'rule_max' => '25'],
                ['key' => 'out', 'sensor_type_id' => $suhu->id, 'label' => 'OUTLET', 'unit' => '°C', 'rom' => '', 'rule_min' => '', 'rule_max' => ''],
            ],
        ])->assertRedirect(route('devices.show', $cold));

        $cold->refresh()->load('channels');
        $this->assertSame(['in', 'out'], $cold->channels->pluck('key')->all());  // same keys, so history stays
        $this->assertEquals(25.0, $cold->channels->firstWhere('key', 'in')->rule_max);
        $this->assertSame(2, $cold->rules()['confirm_seconds']);
        $this->assertEquals(30.0, $other->channels->firstWhere('key', 'in')->fresh()->rule_max);

        $this->travelTo(now()->startOfMinute());
        foreach ([$cold, $other] as $device) {
            $this->read($device, 24.0, 18.0);
        }
        $this->travel(2)->seconds();
        foreach ([$cold, $other] as $device) {
            $this->read($device, 27.0, 18.0);                          // 27 °C: above 25, below 30
        }
        $this->travel(3)->seconds();
        $this->assertSame('ALARM', $this->read($cold, 27.0, 18.0));
        $this->assertSame('NORMAL', $this->read($other, 27.0, 18.0));
    }

    public function test_device_rules_are_required_when_editing(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->put(route('devices.update', $this->device()), ['name' => 'X'])
            ->assertSessionHasErrors(['channels', 'confirm_seconds', 'clear_seconds', 'online_timeout_seconds', 'interval_seconds']);
    }

    public function test_hourly_summaries_are_built_and_shown_on_the_device_page(): void
    {
        $device = $this->device();
        $hour = now()->subHours(2)->startOfHour();
        foreach ([[24.0, 18.0], [26.0, 20.0]] as $i => [$in, $out]) {
            $device->readings()->create([
                'state' => 'NORMAL', 'values' => ['in' => $in, 'out' => $out], 'recorded_at' => $hour->copy()->addMinutes(10 * $i),
            ]);
        }

        app(ReadingSummaries::class)->run();
        app(ReadingSummaries::class)->run();  // re-running does not duplicate

        $row = DB::table('device_channel_hourly')->where('device_id', $device->id)->where('channel_key', 'in')->sole();
        $this->assertEquals(25.0, $row->value_avg);
        $this->assertEquals(26.0, $row->value_max);
        $this->assertSame(2, (int) $row->samples);
        $this->assertSame(2, DB::table('device_channel_hourly')->where('device_id', $device->id)->count());

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Riwayat pembacaan')
            ->assertSee('"key":"in","label":"INLET rata-rata","dashed":false,"data":[25', false);
    }
}
