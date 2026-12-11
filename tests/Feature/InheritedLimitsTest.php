<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SensorType;
use App\Models\User;
use App\Services\DeviceIngest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// A sensor without its own ALARM limits follows the limits of its sensor
// type, live: for the gauge, the per-sensor status and the device ALARM.
class InheritedLimitsTest extends TestCase
{
    use RefreshDatabase;

    private function suhu(): SensorType
    {
        return SensorType::query()->where('driver', 'ds18b20')->sole();
    }

    private function device(): Device
    {
        $device = Device::query()->create([
            'identifier' => 'dev-lim1', 'name' => 'Ruang server', 'device_type' => 'sensors', 'is_enabled' => true,
            'api_token_hash' => hash('sha256', 'x'),
        ]);
        $device->forceFill(['rule_confirm_seconds' => 2, 'rule_clear_seconds' => 2, 'live_state' => 'NORMAL', 'live_at' => now(),
            'last_seen_at' => now(), 'connection_status' => 'online'])->save();

        return $device;
    }

    public function test_empty_limits_follow_the_type_live_and_own_limits_win(): void
    {
        $type = $this->suhu();
        $type->update(['rule_min' => 18, 'rule_max' => 22]);
        $device = $this->device();
        $follows = $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'sensor_type_id' => $type->id]);
        $own = $device->channels()->create(['key' => 's2', 'label' => 'Suhu 2', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'sensor_type_id' => $type->id, 'rule_max' => 30]);

        $this->assertSame([18.0, 22.0], $follows->alarmLimits());
        $this->assertTrue($follows->limitsInherited());
        $this->assertSame('18 – 22 °C (ikut jenis)', $follows->ruleText());
        $this->assertSame([17.2, 22.8], $follows->gaugeRange());
        // Own limits apply per field: the empty bottom still follows the type.
        $this->assertSame([18.0, 30.0], $own->alarmLimits());
        $this->assertSame('18 – 30 °C (bawah ikut jenis)', $own->ruleText());

        $follows->forceFill(['live_value' => 25])->save();
        $this->assertSame('ALARM', $follows->status(true));

        // Changing the type applies at once to sensors without own limits.
        $type->update(['rule_min' => null, 'rule_max' => 26]);
        $fresh = $follows->fresh();
        $this->assertSame([null, 26.0], $fresh->alarmLimits());
        $this->assertSame('NORMAL', $fresh->status(true));
        $this->assertSame([null, 30.0], $own->fresh()->alarmLimits());

        // Widget carries the limits in force for the live JS.
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('devices.show', $device))->assertOk()
            ->assertSee('data-rule-min="" data-rule-max="26"', false)
            ->assertSee('(ikut jenis)');
    }

    public function test_device_alarm_triggers_on_an_inherited_limit(): void
    {
        $type = $this->suhu();
        $type->update(['rule_min' => 18, 'rule_max' => 22]);
        $device = $this->device();
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'sensor_type_id' => $type->id]);
        $device = Device::query()->with('channels')->find($device->id);   // as mqtt:listen loads it

        $ingest = app(DeviceIngest::class);
        $read = function (float $v) use ($ingest, $device) {
            $ingest->recordReading($device, ['r' => [['k' => 's1', 'v' => $v]]]);

            return $device->live_state;
        };
        $this->travelTo(now()->startOfMinute());
        $this->assertSame('NORMAL', $read(20.0));
        $this->travel(1)->seconds();
        $read(23.5);
        $this->travel(3)->seconds();
        $this->assertSame('ALARM', $read(23.5));
        $this->assertStringContainsString('Suhu 1 23.50 °C di atas maksimum 22.00 °C', $device->events()->sole()->details);
    }

    public function test_device_form_shows_the_type_limits_and_new_sensors_start_empty(): void
    {
        $type = $this->suhu();
        $type->update(['rule_min' => 18, 'rule_max' => 22]);
        $this->assertNull($type->channelDefaults()['rule_max']);
        $this->assertSame([18.0, 22.0], [$type->toForm()['rule_min'], $type->toForm()['rule_max']]);

        $device = $this->device();
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => '28B641DC0000009C'], 'sensor_type_id' => $type->id]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('devices.edit', $device))->assertOk()
            ->assertSee('Kosong = ikut batas jenis sensor')
            ->assertSee('limitHint(ch, \'rule_max\')', false);
    }
    private function editForm(Device $device, string $min, string $max): array
    {
        return [
            'name' => 'Ruang server', 'is_enabled' => '1', 'onewire_pin' => '4',
            'location' => 'Ruang uji', 'interval_seconds' => '2', 'confirm_seconds' => '2', 'clear_seconds' => '2', 'online_timeout_seconds' => '120',
            'channels' => [
                ['key' => 's1', 'sensor_type_id' => $this->suhu()->id, 'label' => 'Suhu 1', 'unit' => '°C', 'rom' => '', 'rule_min' => $min, 'rule_max' => $max],
            ],
        ];
    }

    public function test_setting_only_the_bottom_keeps_the_top_from_the_type(): void
    {
        $type = $this->suhu();
        $type->update(['rule_min' => 18, 'rule_max' => 22]);
        $device = $this->device();
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'sensor_type_id' => $type->id]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('devices.update', $device), $this->editForm($device, '15', ''))
            ->assertSessionHasNoErrors();
        $channel = $device->channels()->sole();
        $this->assertSame([15.0, null], [$channel->rule_min, $channel->rule_max]);
        $this->assertSame([15.0, 22.0], $channel->alarmLimits());
        $this->assertSame('15 – 22 °C (atas ikut jenis)', $channel->ruleText());
        $this->assertSame([13.6, 23.4], $channel->gaugeRange());
        $channel->forceFill(['live_value' => 23])->save();
        $this->assertSame('ALARM', $channel->fresh()->status(true));   // top 22 still applies

        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()
            ->assertSee('data-rule-min="15" data-rule-max="22"', false);

        // Device ALARM (mqtt:listen) also uses the inherited top.
        $device = Device::query()->with('channels')->find($device->id);
        $ingest = app(DeviceIngest::class);
        $this->travelTo(now()->startOfMinute());
        $ingest->recordReading($device, ['r' => [['k' => 's1', 'v' => 23.5]]]);
        $this->travel(3)->seconds();
        $ingest->recordReading($device, ['r' => [['k' => 's1', 'v' => 23.5]]]);
        $this->assertSame('ALARM', $device->live_state);
    }

    public function test_setting_only_the_top_keeps_the_bottom_from_the_type(): void
    {
        $type = $this->suhu();
        $type->update(['rule_min' => 18, 'rule_max' => 22]);
        $device = $this->device();
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'sensor_type_id' => $type->id]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->put(route('devices.update', $device), $this->editForm($device, '', '25'))->assertSessionHasNoErrors();
        $channel = $device->channels()->sole();
        $this->assertSame([18.0, 25.0], $channel->alarmLimits());
        $this->assertSame('18 – 25 °C (bawah ikut jenis)', $channel->ruleText());
        $channel->forceFill(['live_value' => 17])->save();
        $this->assertSame('ALARM', $channel->fresh()->status(true));

        // Each empty field keeps following later changes to the type.
        $type->update(['rule_max' => 30]);
        $this->assertSame([18.0, 25.0], $channel->fresh()->alarmLimits());
        $type->update(['rule_min' => 10]);
        $this->assertSame([10.0, 25.0], $channel->fresh()->alarmLimits());
    }

    public function test_one_own_limit_that_crosses_the_type_limit_is_rejected(): void
    {
        $type = $this->suhu();
        $type->update(['rule_min' => 18, 'rule_max' => 22]);
        $device = $this->device();
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'sensor_type_id' => $type->id]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->put(route('devices.update', $device), $this->editForm($device, '25', ''))
            ->assertSessionHasErrors('channels.0.rule_min');
        $this->assertNull($device->channels()->sole()->rule_min);
    }

    public function test_editing_one_type_limit_keeps_the_other(): void
    {
        $type = $this->suhu();
        $type->update(['rule_min' => 18, 'rule_max' => 22]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        // The edit form is prefilled with both limits, so an untouched one is sent back as is.
        $this->actingAs($admin)->get(route('sensor-types.edit', $type))->assertOk()
            ->assertSee('name="rule_min" value="18"', false)
            ->assertSee('name="rule_max" value="22"', false);

        $form = ['name' => $type->name, 'driver' => 'ds18b20', 'unit' => '°C', 'decimals' => '1', 'rule_min' => '16', 'rule_max' => '22'];
        $this->actingAs($admin)->put(route('sensor-types.update', $type), $form)->assertSessionHasNoErrors();
        $this->assertSame([16.0, 22.0], [$type->fresh()->rule_min, $type->fresh()->rule_max]);
    }
}
