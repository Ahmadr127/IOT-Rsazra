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
        ])->assertRedirect(route('settings.edit'))->assertSessionHas('status', 'settings-saved');

        $settings = app(Settings::class);
        $this->assertSame('server-iot.local', $settings->get('broker_host'));
        $this->assertNull($settings->get('display_timezone'));  // timezone comes from the browser
        $this->assertNull($settings->get('temp_high'));  // detection rules are per device
    }

    public function test_invalid_values_are_rejected(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)->put(route('settings.update'), [
            'broker_host' => 'bad host!',
            'broker_port' => 70000,
        ])->assertSessionHasErrors(['broker_host', 'broker_port']);
    }

    public function test_settings_page_has_no_timezone_picker(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)->get(route('settings.edit'))->assertOk()->assertDontSee('display_timezone');
    }

    public function test_pages_use_the_browser_timezone_from_the_cookie(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($user)->withUnencryptedCookie('tz', 'Asia/Makassar')->get(route('dashboard'))
            ->assertOk()->assertSee('data-tz="Asia/Makassar"', false)->assertSee('WITA');
    }

    public function test_unknown_or_missing_timezone_falls_back_to_wib(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($user)->withUnencryptedCookie('tz', 'Mars/Olympus')->get(route('dashboard'))
            ->assertOk()->assertSee('data-tz="Asia/Jakarta"', false);
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('data-tz="Asia/Jakarta"', false);
    }

    public function test_viewer_cannot_open_settings(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('settings.edit'))->assertForbidden();
    }
}
