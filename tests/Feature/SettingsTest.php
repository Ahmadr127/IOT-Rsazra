<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_can_save_settings(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)->get(route('settings.edit'))->assertOk()->assertSee('Batas suhu inlet');

        $this->actingAs($operator)->put(route('settings.update'), [
            'broker_host' => 'server-iot.local',
            'broker_port' => 1883,
            'display_timezone' => 'Asia/Makassar',
            'online_timeout_seconds' => 90,
            'temp_high' => 28.5,
            'delta_min' => 2.5,
            'confirm_seconds' => 10,
            'clear_seconds' => 20,
        ])->assertRedirect(route('settings.edit'))->assertSessionHas('status', 'settings-saved');

        $settings = app(Settings::class);
        $this->assertSame('server-iot.local', $settings->get('broker_host'));
        $this->assertSame('Asia/Makassar', $settings->get('display_timezone'));
        $this->assertSame(28.5, $settings->get('temp_high'));
        $this->assertSame(20, $settings->get('clear_seconds'));
        $this->assertSame('WITA', now()->inDisplayTz()->format('T'));
    }

    public function test_invalid_values_are_rejected(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)->put(route('settings.update'), [
            'broker_host' => 'bad host!',
            'broker_port' => 70000,
            'display_timezone' => 'Europe/London',
            'online_timeout_seconds' => 5,
            'temp_high' => 200,
            'delta_min' => 3,
            'confirm_seconds' => 5,
            'clear_seconds' => 0,
        ])->assertSessionHasErrors(['broker_host', 'broker_port', 'display_timezone', 'online_timeout_seconds', 'temp_high', 'clear_seconds']);
    }

    public function test_viewer_cannot_open_settings(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('settings.edit'))->assertForbidden();
    }
}
