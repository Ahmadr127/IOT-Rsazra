<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SensorType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// "Atur tampilan kartu": the gear button on a gauge or chart card sets that
// card's own scale and ALARM lines, right from the Dashboard or the device
// page. Admins only; the Riwayat "Atur grafik" settings stay as they are.
class SensorCardSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_the_gear_on_gauge_and_chart_cards_only(): void
    {
        $device = $this->makeDevice();

        foreach ([route('dashboard'), route('devices.show', $device)] as $url) {
            $html = $this->asRole(User::ROLE_ADMIN)->get($url)->assertOk()->getContent();
            preg_match_all('/data-card-settings="([^"]*)"/', $html, $m);
            $keys = array_map(fn ($json) => json_decode(html_entity_decode($json), true)['key'], $m[1]);
            sort($keys);
            // g = gauge, c = chart; the number card and the lamp have nothing to set.
            $this->assertSame(['c', 'g'], $keys, $url);
            $this->assertStringContainsString('title="Atur tampilan kartu"', $html);
            $this->assertStringContainsString('x-data="cardSettingsForm()"', $html);
        }
    }

    public function test_operator_and_viewer_get_no_gear_and_cannot_save(): void
    {
        $device = $this->makeDevice();

        foreach ([User::ROLE_OPERATOR, User::ROLE_VIEWER] as $role) {
            $this->asRole($role);
            foreach ([route('dashboard'), route('devices.show', $device)] as $url) {
                $response = $this->get($url);
                if ($response->status() === 403) {
                    continue;
                }
                $html = $response->assertOk()->getContent();
                $this->assertStringNotContainsString('data-card-settings', $html);
                $this->assertStringNotContainsString('cardSettingsForm', $html);
            }
            $this->putJson(route('devices.card-settings.update', [$device, 'g']), ['y_mode' => 'fixed', 'y_min' => 0, 'y_max' => 50, 'show_limits' => true])->assertForbidden();
            $this->deleteJson(route('devices.card-settings.reset', [$device, 'g']))->assertForbidden();
        }
        $this->assertNull($device->fresh()->chart_settings);
    }

    public function test_admin_saves_and_resets_a_card_without_touching_riwayat_settings(): void
    {
        $device = $this->makeDevice();
        $riwayat = ['y_mode' => 'fixed', 'y_min' => 10.0, 'y_max' => 40.0, 'show_limits' => false, 'hidden' => ['n'], 'colors' => ['g' => '#dc2626']];
        $device->forceFill(['chart_settings' => $riwayat])->save();
        $before = $device->fresh()->chartSettings();

        $this->asRole(User::ROLE_ADMIN)
            ->putJson(route('devices.card-settings.update', [$device, 'c']), ['y_mode' => 'fixed', 'y_min' => '0', 'y_max' => '50', 'show_limits' => false])
            ->assertOk()
            ->assertJsonPath('settings.y_mode', 'fixed')
            ->assertJsonPath('settings.show_limits', false);

        $device = $device->fresh();
        $this->assertSame($before, $device->chartSettings());
        $this->assertEquals(['y_mode' => 'fixed', 'y_min' => 0.0, 'y_max' => 50.0, 'show_limits' => false], $device->cardSettings('c'));
        $this->assertSame('auto', $device->cardSettings('g')['y_mode']);

        // Saving "Atur grafik" (Riwayat) and its reset keep the card's look.
        $this->putJson(route('devices.chart-settings.update', $device), [
            'y_mode' => 'auto', 'y_min' => null, 'y_max' => null, 'show_limits' => true, 'hidden' => [], 'colors' => [],
        ])->assertOk();
        $this->assertSame('fixed', $device->fresh()->cardSettings('c')['y_mode']);
        $this->deleteJson(route('devices.chart-settings.reset', $device))->assertOk();
        $this->assertSame('fixed', $device->fresh()->cardSettings('c')['y_mode']);
        $this->assertSame('auto', $device->fresh()->chartSettings()['y_mode']);

        // "Kembalikan bawaan" on the card: nothing stored is left.
        $this->deleteJson(route('devices.card-settings.reset', [$device, 'c']))
            ->assertOk()
            ->assertJsonPath('settings.y_mode', 'auto')
            ->assertJsonPath('settings.show_limits', true);
        $this->assertNull($device->fresh()->chart_settings);
    }

    public function test_card_reset_keeps_riwayat_settings(): void
    {
        $device = $this->makeDevice();
        $device->forceFill(['chart_settings' => ['y_mode' => 'fixed', 'y_min' => 10, 'y_max' => 40]])->save();
        $this->asRole(User::ROLE_ADMIN);

        $this->putJson(route('devices.card-settings.update', [$device, 'g']), ['y_mode' => 'fixed', 'y_min' => 0, 'y_max' => 60])->assertOk();
        $this->deleteJson(route('devices.card-settings.reset', [$device, 'g']))->assertOk();

        $stored = $device->fresh()->chart_settings;
        $this->assertArrayNotHasKey('cards', $stored);
        $this->assertSame('fixed', $device->fresh()->chartSettings()['y_mode']);
    }

    public function test_invalid_values_and_unknown_cards_are_refused(): void
    {
        $device = $this->makeDevice();
        $this->asRole(User::ROLE_ADMIN);
        $url = route('devices.card-settings.update', [$device, 'g']);

        $this->putJson($url, ['y_mode' => 'fixed', 'y_min' => 50, 'y_max' => 20])->assertJsonValidationErrors('y_max');
        $this->putJson($url, ['y_mode' => 'fixed', 'y_min' => 30, 'y_max' => 30])->assertJsonValidationErrors('y_max');
        $this->putJson($url, ['y_mode' => 'fixed', 'y_min' => 'abc', 'y_max' => 30])->assertJsonValidationErrors('y_min');
        $this->putJson($url, ['y_mode' => 'fixed', 'y_min' => 10])->assertJsonValidationErrors('y_max');
        $this->putJson($url, ['y_mode' => 'other'])->assertJsonValidationErrors('y_mode');
        // Number and lamp cards have no look to set; unknown sensors neither.
        $this->putJson(route('devices.card-settings.update', [$device, 'n']), ['y_mode' => 'auto'])->assertNotFound();
        $this->putJson(route('devices.card-settings.update', [$device, 'd']), ['y_mode' => 'auto'])->assertNotFound();
        $this->putJson(route('devices.card-settings.update', [$device, 'nope']), ['y_mode' => 'auto'])->assertNotFound();
        $this->assertNull($device->fresh()->chart_settings);
    }

    public function test_cards_are_drawn_with_the_fixed_scale_and_without_alarm_lines(): void
    {
        $device = $this->makeDevice();
        $device->forceFill(['chart_settings' => ['cards' => [
            'g' => ['y_mode' => 'fixed', 'y_min' => 0, 'y_max' => 60, 'show_limits' => true],
            'c' => ['y_mode' => 'fixed', 'y_min' => -5, 'y_max' => 15.5, 'show_limits' => false],
        ]]])->save();

        foreach ([route('dashboard'), route('devices.show', $device)] as $url) {
            $html = $this->asRole(User::ROLE_VIEWER)->get($url)->assertOk()->getContent();

            // Gauge: the fixed ends instead of the range from the ALARM limits.
            $this->assertMatchesRegularExpression('/data-range-min="0" data-range-max="60"/', $html, $url);
            // Chart: exact min/max, its own scale group, no ALARM lines.
            preg_match('/<canvas data-spark[^>]*>/', $html, $m);
            $canvas = $m[0];
            $this->assertStringContainsString('data-scale="card|dev-card|c"', $canvas);
            $this->assertStringContainsString('data-fixed="1"', $canvas);
            $this->assertStringContainsString('data-y-min="-5" data-y-max="15.5"', $canvas);
            $this->assertStringContainsString('data-limit-lo="" data-limit-hi=""', $canvas);
        }
    }

    public function test_cards_without_settings_draw_as_before(): void
    {
        $device = $this->makeDevice();
        $html = $this->asRole(User::ROLE_VIEWER)->get(route('devices.show', $device))->assertOk()->getContent();

        $gauge = $device->channels()->where('key', 'g')->sole()->gaugeRange();
        $this->assertStringContainsString('data-range-min="'.$gauge[0].'" data-range-max="'.$gauge[1].'"', $html);
        preg_match('/<canvas data-spark[^>]*>/', $html, $m);
        $this->assertStringNotContainsString('data-fixed', $m[0]);
        $this->assertStringContainsString('data-limit-lo="18" data-limit-hi="22"', $m[0]);
    }

    private function asRole(string $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]));
    }

    private function makeDevice(): Device
    {
        $gaugeType = SensorType::query()->where('driver', 'ds18b20')->sole();
        $gaugeType->update(['display' => 'gauge']);
        $chartType = SensorType::query()->create(['name' => 'Tekanan grafik', 'driver' => 'analog', 'unit' => 'bar', 'decimals' => 1,
            'settings' => ['min' => 0, 'max' => 10, 'v_min' => 0, 'v_max' => 3, 'divider' => 1], 'display' => 'chart']);
        $numberType = SensorType::query()->create(['name' => 'RH angka', 'driver' => 'analog', 'unit' => '%RH', 'decimals' => 1,
            'settings' => ['min' => 0, 'max' => 100, 'v_min' => 0, 'v_max' => 3, 'divider' => 1], 'display' => 'number']);
        $door = SensorType::query()->create(['name' => 'Pintu', 'driver' => 'digital', 'decimals' => 0,
            'settings' => ['pull' => 'up', 'active_low' => false, 'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on']]);

        $device = Device::query()->create([
            'identifier' => 'dev-card', 'name' => 'Ruang server', 'device_type' => 'sensors', 'is_enabled' => true,
            'api_token_hash' => hash('sha256', 'x'),
        ]);
        $device->channels()->createMany([
            ['key' => 'g', 'label' => 'Suhu rak', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => '28B641DC0000009C'], 'rule_max' => 30, 'sensor_type_id' => $gaugeType->id, 'position' => 1],
            ['key' => 'c', 'label' => 'Tekanan', 'type' => 'analog', 'unit' => 'bar', 'settings' => ['pin' => 35, 'min' => 0, 'max' => 10], 'rule_min' => 18, 'rule_max' => 22, 'sensor_type_id' => $chartType->id, 'position' => 2],
            ['key' => 'n', 'label' => 'RH', 'type' => 'analog', 'unit' => '%RH', 'settings' => ['pin' => 34], 'sensor_type_id' => $numberType->id, 'position' => 3],
            ['key' => 'd', 'label' => 'Pintu', 'type' => 'digital', 'unit' => '', 'settings' => ['pin' => 27], 'sensor_type_id' => $door->id, 'position' => 4],
        ]);
        $device->channels()->update(['live_value' => 20.5, 'live_at' => now()]);
        $device->forceFill(['live_state' => 'NORMAL', 'live_at' => now(), 'last_seen_at' => now(), 'connection_status' => 'online'])->save();

        return $device->fresh();
    }
}
