<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// "Atur grafik": per-device chart settings. Admins change them, everybody
// else sees the charts drawn with them.
class ChartSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_device_without_saved_settings_uses_the_defaults(): void
    {
        $device = $this->makeDevice();

        $s = $device->chartSettings();
        $this->assertSame(30, $s['window']);
        $this->assertSame('auto', $s['y_mode']);
        $this->assertNull($s['y_min']);
        $this->assertNull($s['y_max']);
        $this->assertTrue($s['show_limits']);
        $this->assertSame([], $s['hidden']);
        // Palette colours in sensor order; the on/off input is not charted.
        $this->assertSame(['in' => '#007774', 'out' => '#6b7280'], $s['colors']);
    }

    public function test_saved_settings_drop_sensors_the_device_no_longer_has(): void
    {
        $device = $this->makeDevice();
        $device->forceFill(['chart_settings' => ['window' => 99, 'hidden' => ['out', 'gone'], 'colors' => ['in' => '#ABCDEF', 'gone' => '#000000']]])->save();

        $s = $device->fresh()->chartSettings();
        $this->assertSame(30, $s['window']);
        $this->assertSame(['out'], $s['hidden']);
        $this->assertSame(['in' => '#abcdef', 'out' => '#6b7280'], $s['colors']);
    }

    public function test_admin_can_save_and_reset_the_settings(): void
    {
        $device = $this->makeDevice();

        $this->asRole(User::ROLE_ADMIN)
            ->putJson(route('devices.chart-settings.update', $device), $this->valid([
                'window' => 60, 'y_mode' => 'fixed', 'y_min' => 10, 'y_max' => 40, 'show_limits' => false,
                'hidden' => ['out'], 'colors' => ['in' => '#DC2626', 'out' => '#6b7280'],
            ]))
            ->assertOk()
            ->assertJsonPath('settings.window', 60)
            ->assertJsonPath('settings.colors.in', '#dc2626');

        $stored = $device->fresh()->chart_settings;
        $this->assertSame(60, $stored['window']);
        $this->assertSame('fixed', $stored['y_mode']);
        $this->assertEquals(10, $stored['y_min']);
        $this->assertEquals(40, $stored['y_max']);
        $this->assertFalse($stored['show_limits']);
        $this->assertSame(['out'], $stored['hidden']);
        // Only the colour that differs from the palette is kept.
        $this->assertSame(['in' => '#dc2626'], $stored['colors']);

        $this->deleteJson(route('devices.chart-settings.reset', $device))
            ->assertOk()
            ->assertJsonPath('settings.window', 30);
        $this->assertNull($device->fresh()->chart_settings);
    }

    public function test_invalid_settings_are_refused(): void
    {
        $device = $this->makeDevice();
        $this->asRole(User::ROLE_ADMIN);
        $url = route('devices.chart-settings.update', $device);

        $this->putJson($url, $this->valid(['window' => 45]))->assertJsonValidationErrors('window');
        $this->putJson($url, $this->valid(['y_mode' => 'fixed', 'y_min' => 30, 'y_max' => 20]))->assertJsonValidationErrors('y_max');
        $this->putJson($url, $this->valid(['y_mode' => 'fixed', 'y_min' => 30, 'y_max' => 30]))->assertJsonValidationErrors('y_max');
        $this->putJson($url, $this->valid(['y_mode' => 'fixed', 'y_min' => null, 'y_max' => 30]))->assertJsonValidationErrors('y_min');
        $this->putJson($url, $this->valid(['colors' => ['in' => 'red']]))->assertJsonValidationErrors('colors.in');
        $this->putJson($url, $this->valid(['colors' => ['in' => '#12345']]))->assertJsonValidationErrors('colors.in');
        // Only palette colours can be saved now, even if well-formed.
        $this->putJson($url, $this->valid(['colors' => ['in' => '#ff0000']]))
            ->assertJsonValidationErrors(['colors.in' => 'Pilih salah satu warna yang tersedia.']);
        $this->putJson($url, $this->valid(['hidden' => ['nope']]))->assertJsonValidationErrors('hidden.0');
        // The on/off input is not a charted sensor.
        $this->putJson($url, $this->valid(['hidden' => ['door']]))->assertJsonValidationErrors('hidden.0');
        $this->putJson($url, $this->valid(['colors' => ['nope' => '#dc2626']]))->assertJsonValidationErrors('colors');

        $this->assertNull($device->fresh()->chart_settings);
    }

    public function test_every_default_colour_is_in_the_palette(): void
    {
        foreach (Device::CHART_COLORS as $color) {
            $this->assertArrayHasKey($color, Device::CHART_PALETTE);
        }
    }

    public function test_colour_saved_before_the_palette_still_draws_and_maps_to_nearest_palette_colour(): void
    {
        $device = $this->makeDevice();
        // #ff0000 and #a16207 were possible with the old free colour picker.
        $device->forceFill(['chart_settings' => ['colors' => ['in' => '#ff0000', 'out' => '#a16207']]])->save();
        $device = $device->fresh();

        // Charts keep the stored colour as it is.
        $this->assertSame(['in' => '#ff0000', 'out' => '#a16207'], $device->chartSettings()['colors']);
        $this->asRole(User::ROLE_ADMIN)
            ->getJson(route('devices.trend', $device))
            ->assertOk()
            ->assertJsonPath('settings.colors.in', '#ff0000');

        // The dialog preselects the nearest palette colour.
        $payload = $device->chartSettingsPayload();
        $this->assertSame(['in' => '#dc2626', 'out' => '#ea580c'], $payload['choices']);
        $this->assertCount(count(Device::CHART_PALETTE), $payload['palette']);
        $this->assertSame(['hex' => '#dc2626', 'name' => 'Merah'], $payload['palette'][1]);

        // Saving that preselection is accepted.
        $this->putJson(route('devices.chart-settings.update', $device), $this->valid(['colors' => $payload['choices']]))
            ->assertOk()
            ->assertJsonPath('settings.colors.out', '#ea580c');
    }

    public function test_operator_and_viewer_cannot_change_the_settings(): void
    {
        $device = $this->makeDevice();

        foreach ([User::ROLE_OPERATOR, User::ROLE_VIEWER] as $role) {
            $this->asRole($role)->putJson(route('devices.chart-settings.update', $device), $this->valid())->assertForbidden();
            $this->deleteJson(route('devices.chart-settings.reset', $device))->assertForbidden();
        }
        $this->assertNull($device->fresh()->chart_settings);
    }

    public function test_only_admins_see_the_button(): void
    {
        $device = $this->makeDevice();
        $device->readings()->create(['recorded_at' => now(), 'values' => ['in' => 22.5, 'out' => 24.0]]);

        foreach ([route('dashboard'), route('devices.show', $device)] as $page) {
            $this->asRole(User::ROLE_ADMIN)->get($page)->assertOk()->assertSee('data-chart-settings=', false)->assertSee('x-data="chartSettingsForm()"', false);
            $this->asRole(User::ROLE_OPERATOR)->get($page)->assertOk()->assertDontSee('data-chart-settings=', false)->assertDontSee('chartSettingsForm', false);
        }
    }

    public function test_trend_endpoint_uses_the_device_window(): void
    {
        $device = $this->makeDevice();
        $device->forceFill(['live_at' => null])->save(); // no extra live point
        foreach ([5, 20, 45, 70] as $minutesAgo) {
            $device->readings()->create(['recorded_at' => now()->subMinutes($minutesAgo), 'values' => ['in' => $minutesAgo, 'out' => 1]]);
        }
        $this->asRole(User::ROLE_OPERATOR);

        // Default window: 30 minutes.
        $this->getJson(route('devices.trend', $device))->assertOk()
            ->assertJsonPath('minutes', 30)
            ->assertJsonPath('windowMs', 30 * 60000)
            ->assertJsonPath('points', 2)
            ->assertJsonCount(2, 'series');

        $device->forceFill(['chart_settings' => ['window' => 60]])->save();
        $this->getJson(route('devices.trend', $device))->assertOk()
            ->assertJsonPath('minutes', 60)
            ->assertJsonPath('settings.window', 60)
            ->assertJsonPath('points', 3);

        // Asked for more than 60 minutes: capped.
        $this->getJson(route('devices.trend', [$device, 'minutes' => 600]))->assertOk()
            ->assertJsonPath('minutes', 60)
            ->assertJsonPath('points', 3);
        $this->getJson(route('devices.trend', [$device, 'minutes' => 15]))->assertOk()
            ->assertJsonPath('points', 1);
    }

    public function test_dashboard_chart_carries_the_settings(): void
    {
        $device = $this->makeDevice();
        $device->forceFill(['chart_settings' => ['window' => 15, 'hidden' => ['out']]])->save();
        $device->readings()->create(['recorded_at' => now(), 'values' => ['in' => 22.5, 'out' => 24.0]]);

        $this->asRole(User::ROLE_VIEWER)->get(route('dashboard'))->assertOk()
            ->assertSee('<span id="trend-minutes">15</span> menit', false)
            ->assertSee('"windowMs":900000', false)
            ->assertSee('"hidden":["out"]', false);
    }

    /** @return array<string, mixed> */
    private function valid(array $overrides = []): array
    {
        return array_merge([
            'window' => 30, 'y_mode' => 'auto', 'y_min' => null, 'y_max' => null,
            'show_limits' => true, 'hidden' => [], 'colors' => ['in' => '#007774', 'out' => '#6b7280'],
        ], $overrides);
    }

    private function asRole(string $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]));
    }

    private function makeDevice(): Device
    {
        $device = Device::query()->create([
            'identifier' => 'dev-chart',
            'name' => 'Ruang server',
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
        $device->channels()->create(['key' => 'in', 'label' => 'INLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'rule_max' => 26, 'position' => 1]);
        $device->channels()->create(['key' => 'out', 'label' => 'OUTLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => [], 'position' => 2]);
        $device->channels()->create(['key' => 'door', 'label' => 'Pintu', 'type' => 'digital', 'unit' => '', 'settings' => [], 'position' => 3]);
        $device->forceFill(['live_at' => now(), 'last_seen_at' => now(), 'connection_status' => 'online', 'live_state' => 'NORMAL'])->save();

        return $device->fresh();
    }
}
