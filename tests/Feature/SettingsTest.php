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

        $this->actingAs($operator)->get(route('settings.edit'))->assertOk()->assertSee('Alamat server');

        $this->actingAs($operator)->put(route('settings.update'), [
            'broker_host' => 'server-iot.local',
            'broker_port' => 1883,
            'display_timezone' => 'Asia/Makassar',
        ])->assertRedirect(route('settings.edit'))->assertSessionHas('status', 'settings-saved');

        $settings = app(Settings::class);
        $this->assertSame('server-iot.local', $settings->get('broker_host'));
        $this->assertSame('Asia/Makassar', $settings->get('display_timezone'));
        $this->assertNull($settings->get('temp_high'));  // detection rules are per device
        $this->assertSame('WITA', now()->inDisplayTz()->format('T'));
    }

    public function test_invalid_values_are_rejected(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)->put(route('settings.update'), [
            'broker_host' => 'bad host!',
            'broker_port' => 70000,
            'display_timezone' => 'Europe/London',
        ])->assertSessionHasErrors(['broker_host', 'broker_port', 'display_timezone']);
    }

    public function test_viewer_cannot_open_settings(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('settings.edit'))->assertForbidden();
    }
}
