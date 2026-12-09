<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HostWifi;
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

    private function fakeHostSsid(?string $ssid): void
    {
        $this->app->instance(HostWifi::class, new class($ssid) extends HostWifi
        {
            public function __construct(private ?string $ssid) {}

            public function currentSsid(): ?string
            {
                return $this->ssid;
            }
        });
    }

    private function saveWifi(string $ssid, string $password): void
    {
        app(Settings::class)->save([
            'new_device_wifi_ssid' => $ssid,
            'new_device_wifi_password' => Settings::encryptWifiPassword($password),
        ]);
    }

    public function test_page_shows_saved_ssid_but_never_the_password(): void
    {
        $this->fakeHostSsid('KantorWifi');
        $this->saveWifi('KantorWifi', 'rahasia-wifi-123');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('settings.edit'))->assertOk()
            ->assertSee('Tersimpan sekarang')
            ->assertSee('value="KantorWifi"', false)
            ->assertSee('Tampilkan')
            ->assertDontSee('rahasia-wifi-123')
            ->assertDontSee('Laptop sekarang di Wi-Fi');
    }

    public function test_page_warns_when_laptop_is_on_another_wifi(): void
    {
        $this->fakeHostSsid('WifiLain');
        $this->saveWifi('Ryann', 'rahasia-wifi-123');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('settings.edit'))->assertOk()
            ->assertSee('Laptop sekarang di Wi-Fi <strong>WifiLain</strong>, perangkat baru akan dipasang ke <strong>Ryann</strong>', false);
    }

    public function test_unknown_laptop_wifi_shows_no_warning(): void
    {
        $this->fakeHostSsid(null);
        $this->saveWifi('Ryann', 'rahasia-wifi-123');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('settings.edit'))->assertOk()
            ->assertSee('tidak diketahui')->assertDontSee('Laptop sekarang di Wi-Fi');
    }

    public function test_admin_can_reveal_wifi_password(): void
    {
        $this->saveWifi('KantorWifi', 'rahasia-wifi-123');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($admin)->postJson(route('settings.wifi.reveal'))
            ->assertOk()->assertExactJson(['password' => 'rahasia-wifi-123']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_only_admins_can_reveal_wifi_password(): void
    {
        $this->saveWifi('KantorWifi', 'rahasia-wifi-123');

        $this->postJson(route('settings.wifi.reveal'))->assertUnauthorized();
        foreach ([User::ROLE_OPERATOR, User::ROLE_VIEWER] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->postJson(route('settings.wifi.reveal'))->assertForbidden();
        }

        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);
        $this->actingAs($operator)->get(route('settings.edit'))->assertOk()
            ->assertSee('hanya admin yang bisa melihat')->assertDontSee('rahasia-wifi-123');
    }

    public function test_blank_password_keeps_the_stored_one(): void
    {
        $this->saveWifi('KantorWifi', 'rahasia-wifi-123');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->put(route('settings.update'), [
            'broker_port' => 1883,
            'new_device_wifi_ssid' => 'KantorWifi2',
            'new_device_wifi_password' => '',
        ])->assertRedirect(route('settings.edit'));

        $settings = app(Settings::class);
        $settings->save([]);  // drop the cached values
        $this->assertSame('KantorWifi2', $settings->get('new_device_wifi_ssid'));
        $this->assertSame('rahasia-wifi-123', $settings->newDeviceWifiPassword());
    }

    public function test_netsh_output_is_parsed_for_the_ssid(): void
    {
        $out = "    Name                   : Wi-Fi
    State                  : connected
    SSID                   : Kantor Lt 2
    AP BSSID               : aa:bb:cc:dd:ee:ff
";
        $this->assertSame('Kantor Lt 2', HostWifi::parseSsid($out));
        $this->assertNull(HostWifi::parseSsid("    State                  : disconnected
"));
    }
}
