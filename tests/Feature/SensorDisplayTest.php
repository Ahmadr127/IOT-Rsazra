<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SensorType;
use App\Models\User;
use App\Support\SensorWidget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// "Tampilan" of a sensor type: gauge, number, status lamp or chart, drawn
// per sensor on the Dashboard and the device page.
class SensorDisplayTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function analog(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Tekanan', 'driver' => 'analog', 'unit' => 'bar', 'decimals' => '2',
            'v_min' => '0.5', 'v_max' => '4.5', 'divider' => '1.5', 'min' => '0', 'max' => '10',
        ], $overrides);
    }

    private function digital(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Pintu', 'driver' => 'digital', 'pull' => 'up', 'active_low' => '0',
            'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on',
        ], $overrides);
    }

    public function test_tampilan_is_validated_and_saved_with_driver_defaults(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('sensor-types.create'))->assertOk()
            ->assertSee('Tampilan')->assertSee('Lampu status')->assertDontSee('Rentang min')->assertSee('mengikuti batas ALARM');

        // A display the driver cannot show.
        $this->actingAs($admin)->post(route('sensor-types.store'), $this->digital(['display' => 'gauge']))->assertSessionHasErrors('display');
        $this->actingAs($admin)->post(route('sensor-types.store'), $this->analog(['display' => 'lamp']))->assertSessionHasErrors('display');
        $this->assertSame(0, SensorType::query()->whereIn('name', ['Tekanan', 'Pintu'])->count());

        $this->actingAs($admin)->post(route('sensor-types.store'), $this->analog(['display' => 'gauge', 'range_min' => '-1', 'range_max' => '12']))
            ->assertRedirect(route('sensor-types.index'));
        $pressure = SensorType::query()->where('name', 'Tekanan')->sole();
        $this->assertSame('gauge', $pressure->display);
        // A posted range is ignored: there is no such column any more.
        $this->assertArrayNotHasKey('range_min', $pressure->getAttributes());

        // Without a choice each driver gets its default.
        $this->actingAs($admin)->post(route('sensor-types.store'), $this->digital())->assertRedirect(route('sensor-types.index'));
        $this->assertSame('lamp', SensorType::query()->where('name', 'Pintu')->value('display'));
        $this->actingAs($admin)->post(route('sensor-types.store'), $this->analog(['name' => 'Arus', 'unit' => 'A']))->assertRedirect();
        $this->assertSame('gauge', SensorType::query()->where('name', 'Arus')->value('display'));

        // Changing it.
        $this->actingAs($admin)->put(route('sensor-types.update', $pressure), $this->analog(['display' => 'chart']))->assertRedirect();
        $this->assertSame('chart', $pressure->fresh()->display);

        $this->actingAs($admin)->get(route('sensor-types.index'))->assertOk()->assertSee('Grafik')->assertSee('Lampu status');
    }

    public function test_migration_gives_existing_types_the_default_of_their_driver(): void
    {
        $dropRange = require database_path('migrations/2026_12_10_000004_drop_display_range_from_sensor_types.php');
        $migration = require database_path('migrations/2026_12_10_000001_add_display_to_sensor_types.php');
        $dropRange->down();
        $migration->down();
        $now = now();
        DB::table('sensor_types')->insert([
            'name' => 'Saklar lama', 'driver' => 'digital', 'unit' => null, 'decimals' => 0,
            'settings' => json_encode(['on_label' => 'Aktif', 'off_label' => 'Normal']), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $migration->up();
        $dropRange->up();

        $this->assertSame('lamp', SensorType::query()->where('name', 'Saklar lama')->value('display'));
        $this->assertSame(['gauge'], SensorType::query()->where('driver', '!=', 'digital')->distinct()->pluck('display')->all());
        $this->assertSame(3, SensorType::query()->where('driver', '!=', 'digital')->count());  // Suhu, Tekanan, Kelembapan (DHT)
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('sensor_types', 'range_min'));
    }

    public function test_gauge_range_and_zones(): void
    {
        $device = $this->device();
        $suhu = SensorType::query()->where('driver', 'ds18b20')->value('id');
        $channel = fn (string $key, array $attrs) => $device->channels()->create(array_merge(
            ['key' => $key, 'label' => $key, 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'sensor_type_id' => $suhu], $attrs));

        // Upper limit only: from 0 to 20% of that span above the limit; yellow is the last 10% before the limit.
        $temp = $channel('s1', ['rule_max' => 30]);
        $this->assertSame([0.0, 36.0], $temp->gaugeRange());
        $zones = SensorWidget::zones($temp);
        $this->assertSame(['#047857', '#EAB308', '#DC2626'], array_column($zones, 'color'));
        $this->assertEqualsWithDelta(26.4, $zones[1]['from'], 0.001);
        $this->assertSame(30.0, $zones[2]['from']);
        // A low upper limit: the scale starts 10 below it.
        $this->assertSame([-28.0, -16.0], $channel('s2', ['rule_max' => -18])->gaugeRange());

        // Lower limit only: max(|limit|, 10) above it, 20% of that below it.
        $this->assertSame([16.0, 40.0], $channel('s3', ['rule_min' => 20])->gaugeRange());
        $this->assertSame([-2.0, 10.0], $channel('s4', ['rule_min' => 0])->gaugeRange());

        // Both limits: 20% of the gap beyond each limit (16.2–28.8, rounded out), so readings past a limit stay on the red part.
        $both = $channel('s5', ['rule_min' => 18, 'rule_max' => 27]);
        $this->assertSame([16.0, 29.0], $both->gaugeRange());
        $this->assertSame(['#DC2626', '#EAB308', '#047857', '#EAB308', '#DC2626'], array_column(SensorWidget::zones($both), 'color'));

        // No limits: 0–100, or the calibrated range of an analog sensor.
        $this->assertSame([0.0, 100.0], $channel('s6', [])->gaugeRange());
        $type = SensorType::query()->where('driver', 'analog')->sole();
        $pressure = $device->channels()->create(['key' => 's7', 'label' => 'P', 'type' => 'analog', 'unit' => 'bar', 'sensor_type_id' => $type->id,
            'settings' => ['pin' => 34, 'min' => 0, 'max' => 10]]);
        $this->assertSame([0.0, 10.0], $pressure->gaugeRange());
        // With limits the analog range follows them too.
        $pressure->update(['rule_min' => 2, 'rule_max' => 8]);
        $this->assertSame([0.8, 9.2], $pressure->fresh()->gaugeRange());
    }

    public function test_widgets_render_on_dashboard_and_device_page_by_type(): void
    {
        $admin = $this->admin();
        $gaugeType = SensorType::query()->where('driver', 'ds18b20')->sole();
        $numberType = SensorType::query()->create(['name' => 'Kelembapan analog', 'driver' => 'analog', 'unit' => '%RH', 'decimals' => 1,
            'settings' => ['min' => 0, 'max' => 100, 'v_min' => 0, 'v_max' => 3, 'divider' => 1], 'display' => 'number']);
        $chartType = SensorType::query()->where('driver', 'analog')->where('name', '!=', 'Kelembapan analog')->sole();
        $chartType->update(['display' => 'chart']);
        $door = SensorType::query()->create(['name' => 'Pintu', 'driver' => 'digital', 'decimals' => 0,
            'settings' => ['pull' => 'up', 'active_low' => false, 'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on']]);
        $this->assertSame('lamp', $door->display);

        $device = $this->device();
        $device->channels()->createMany([
            ['key' => 's1', 'label' => 'Suhu rak', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => '28B641DC0000009C'], 'rule_max' => 30, 'sensor_type_id' => $gaugeType->id, 'position' => 1],
            ['key' => 's2', 'label' => 'RH', 'type' => 'analog', 'unit' => '%RH', 'settings' => ['pin' => 34, 'decimals' => 1], 'sensor_type_id' => $numberType->id, 'position' => 2],
            ['key' => 's3', 'label' => 'Tekanan', 'type' => 'analog', 'unit' => 'bar', 'settings' => ['pin' => 35, 'min' => 0, 'max' => 10], 'sensor_type_id' => $chartType->id, 'position' => 3],
            ['key' => 's4', 'label' => 'Pintu', 'type' => 'digital', 'unit' => '', 'settings' => ['pin' => 27, 'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on'], 'sensor_type_id' => $door->id, 'position' => 4],
        ]);
        // Readings over the last hours: the door opened and closed again.
        foreach ([[-180, 20.0, 50.0, 2.0, 0], [-120, 24.0, 55.0, 3.0, 1], [-60, 28.0, 60.0, 4.0, 0]] as [$min, $t, $rh, $p, $d]) {
            $device->readings()->create(['state' => 'NORMAL', 'values' => ['s1' => $t, 's2' => $rh, 's3' => $p, 's4' => $d], 'recorded_at' => now()->addMinutes($min)]);
        }
        // Older than 24 hours: not in min / avg / max.
        $device->readings()->create(['state' => 'NORMAL', 'values' => ['s1' => 99.0, 's2' => 1.0, 's3' => 9.0, 's4' => 1], 'recorded_at' => now()->subHours(30)]);
        foreach (['s1' => 31.5, 's2' => 60.0, 's3' => 4.0, 's4' => 1] as $key => $value) {
            $device->channels()->where('key', $key)->update(['live_value' => $value, 'live_at' => now()]);
        }

        $history = SensorWidget::history(collect([$device->fresh()->load('channels')]))[$device->id];
        $this->assertEquals(['min' => 20.0, 'avg' => 24.0, 'max' => 28.0], $history['stats']['s1']);
        $this->assertSame(3, $history['timeline']['s4']['count']);   // opened, closed, opened again (live value)
        $this->assertNotEmpty($history['spark']['s3']);

        foreach ([route('dashboard'), route('devices.show', $device)] as $page) {
            $this->actingAs($admin)->get($page)->assertOk()
                ->assertSee('data-widget="gauge"', false)
                ->assertSee('data-widget="number"', false)
                ->assertSee('data-widget="chart"', false)
                ->assertSee('data-widget="lamp"', false)
                ->assertSee('data-needle', false)
                ->assertSee('data-spark=', false)
                ->assertSee('data-lamp', false)
                ->assertSee('perubahan dalam 24 jam')
                ->assertSee('Rata-rata')
                ->assertSee('24.00')                          // average of Suhu rak
                // 31.5 °C is over the 30 °C limit: that sensor shows ALARM in red.
                ->assertSee('class="status status-alarm" data-widget-status', false)
                ->assertSee('color: #DC2626', false);
        }

        // Dashboard: a monitoring wall of big cards, each with its device, its
        // own status tint and the last update time. The device page keeps the
        // medium cards.
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('sensor-wall', false)
            ->assertSee('data-status="ALARM"', false)
            ->assertSee('text-6xl', false)
            ->assertSee('Ruang server')
            ->assertSee('Diperbarui')
            ->assertSee('data-field="at"', false);
        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()
            ->assertDontSee('sensor-wall', false)
            ->assertSee('data-status="ALARM"', false);

        // A background refresh of the device page redraws the widgets too.
        $this->actingAs($admin)->withHeaders(['X-Live-Refresh' => '1'])->get(route('devices.show', $device))
            ->assertOk()->assertSee('id="device-sensors"', false)->assertSee('data-widget="lamp"', false);

        // Offline: every widget grey.
        $device->forceFill(['connection_status' => 'offline'])->save();
        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()
            ->assertSee('class="status status-offline" data-widget-status', false)
            ->assertSee('data-status="OFFLINE"', false)
            ->assertDontSee('class="status status-alarm" data-widget-status', false);
    }

    // A board re-registered minutes ago: its chart still has a line (one-minute
    // points, not one 10-minute point), and a chart without any reading keeps its
    // canvas so the first live reading draws it; the note hides once there is data.
    public function test_chart_of_a_new_board_has_a_line_and_an_empty_chart_keeps_its_canvas(): void
    {
        $admin = $this->admin();
        $type = SensorType::query()->where('driver', 'ds18b20')->sole();
        $type->update(['display' => 'chart']);
        $device = $this->device();
        $device->channels()->createMany([
            ['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => '28B641DC0000009C'], 'sensor_type_id' => $type->id, 'position' => 1],
            ['key' => 's2', 'label' => 'Suhu 2', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => '28B641DC0000009D'], 'sensor_type_id' => $type->id, 'position' => 2],
        ]);
        // Seven minutes of readings, one every 30 seconds, for s1 only.
        for ($i = 14; $i >= 1; $i--) {
            $device->readings()->create(['state' => 'NORMAL', 'values' => ['s1' => 20 + $i / 10], 'recorded_at' => now()->subSeconds($i * 30)]);
        }
        $device->channels()->where('key', 's1')->update(['live_value' => 20.0, 'live_at' => now()]);

        $spark = SensorWidget::history(collect([$device->fresh()->load('channels')]))[$device->id]['spark'];
        $this->assertGreaterThanOrEqual(7, count($spark['s1']));
        $this->assertSame([], $spark['s2']);
        $times = array_column($spark['s1'], 0);
        $this->assertSame($times, array_values(array_unique($times)));
        $this->assertSame($device->channels()->where('key', 's1')->first()->live_at->getTimestampMs(), end($spark['s1'])[0]);   // ends at the live value

        // A single reading is one point; a full day is thinned to 10-minute points.
        $this->assertCount(1, SensorWidget::spark([[1000, 5.0]]));
        $day = array_map(fn ($i) => [$i * 30000, 1.0], range(0, 2879));
        $this->assertContains(count(SensorWidget::spark($day)), [144, 145]);

        $html = $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'data-spark="'));
        $this->assertSame(2, substr_count($html, 'data-spark-empty'));
        $this->assertSame(1, preg_match_all('/data-spark-empty[^>]*style="display:none"/', $html));
        $this->assertStringContainsString('Belum ada data 24 jam', $html);
        $this->assertStringContainsString('data-spark="[]"', $html);
    }

    // Two sensors of one type look the same on the wall: the line takes the
    // status colour (not the device's "Atur grafik" colours, those are for
    // Riwayat) and the Y axis starts from the ALARM limits' gauge range.
    public function test_charts_of_one_type_share_colour_and_y_range(): void
    {
        $admin = $this->admin();
        $type = SensorType::query()->where('driver', 'ds18b20')->sole();
        $type->update(['display' => 'chart', 'rule_min' => 18, 'rule_max' => 22]);
        $device = $this->device();
        $device->forceFill(['chart_settings' => ['colors' => ['s1' => '#007774', 's2' => '#71717A']]])->save();
        $device->channels()->createMany([
            ['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => '28B641DC0000009C'], 'sensor_type_id' => $type->id, 'position' => 1],
            ['key' => 's2', 'label' => 'Suhu 2', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => '28B641DC0000009D'], 'sensor_type_id' => $type->id, 'position' => 2],
        ]);
        $device->channels()->update(['live_value' => 21.4, 'live_at' => now()]);

        $html = $this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent();
        preg_match_all('/<canvas data-spark[^>]*>/', $html, $m);
        $this->assertCount(2, $m[0]);
        foreach ($m[0] as $canvas) {
            $this->assertStringContainsString('data-color="#047857"', $canvas);
            $this->assertStringContainsString('data-scale="'.$type->id.'|17.2|22.8|°C"', $canvas);
            $this->assertStringContainsString('data-y-min="17.2" data-y-max="22.8"', $canvas);
            $this->assertStringContainsString('data-limit-lo="18" data-limit-hi="22"', $canvas);
        }
    }

    private function device(): Device
    {
        $device = Device::query()->create([
            'identifier' => 'dev-tamp', 'name' => 'Ruang server', 'device_type' => 'sensors', 'is_enabled' => true,
            'api_token_hash' => hash('sha256', 'x'),
        ]);
        $device->forceFill(['live_state' => 'NORMAL', 'live_at' => now(), 'last_seen_at' => now(), 'connection_status' => 'online'])->save();

        return $device;
    }
}
