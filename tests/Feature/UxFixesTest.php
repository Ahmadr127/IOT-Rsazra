<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\ListenerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Device list live refresh target, last-admin guard on account deletion,
// "Nonaktifkan" confirmation, plain listener banners for non-admins and the
// forgotten-password hint on the login page.
class UxFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_device_list_has_the_id_live_refresh_swaps(): void
    {
        $this->makeDevice('dev-a');

        $this->actingAs($this->user(User::ROLE_VIEWER))->get(route('devices.index'))
            ->assertOk()
            ->assertSee('id="device-list"', false)
            ->assertSee('"device-list"', false);
    }

    public function test_sole_admin_cannot_delete_own_account(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);

        $this->actingAs($admin)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertRedirect('/profile')
            ->assertSessionHasErrorsIn('userDeletion', ['password' => User::LAST_ADMIN_MESSAGE]);

        $this->assertNotNull($admin->fresh());
        $this->assertAuthenticatedAs($admin);
    }

    public function test_admin_can_delete_own_account_when_another_admin_exists(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->user(User::ROLE_ADMIN);

        $this->actingAs($admin)
            ->delete('/profile', ['password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($admin->fresh());
    }

    public function test_sole_admin_cannot_lose_admin_role(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);

        $this->actingAs($admin)->from(route('admin.users.index'))
            ->patch(route('admin.users.role.update', $admin), ['role' => User::ROLE_VIEWER])
            ->assertSessionHasErrors(['role' => User::LAST_ADMIN_MESSAGE]);

        $this->assertSame(User::ROLE_ADMIN, $admin->fresh()->role);
    }

    public function test_disable_button_asks_for_confirmation(): void
    {
        $device = $this->makeDevice('dev-a');
        $admin = $this->user(User::ROLE_ADMIN);

        $this->actingAs($admin)->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Nonaktifkan')
            ->assertSee('onsubmit="return confirm(', false)
            ->assertSee('Perangkat berhenti dipantau.');

        // Turning it back on needs no confirmation.
        $device->forceFill(['is_enabled' => false])->save();
        $this->actingAs($admin)->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Aktifkan')
            ->assertDontSee('Perangkat berhenti dipantau.');
    }

    public function test_listener_down_banner_is_plain_for_non_admins(): void
    {
        $this->travelTo(now()->startOfMinute());
        ListenerHealth::connected();
        $this->travel(10)->minutes();

        $this->actingAs($this->user(User::ROLE_OPERATOR))->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Server data mati, hubungi IT.')
            ->assertDontSee('mqtt:listen')
            ->assertDontSee('Mosquitto');
    }

    public function test_listener_down_banner_stays_detailed_for_admins(): void
    {
        $this->travelTo(now()->startOfMinute());
        ListenerHealth::connected();
        $this->travel(10)->minutes();

        $this->actingAs($this->user(User::ROLE_ADMIN))->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Server penerima data mati')
            ->assertSee('php artisan mqtt:listen')
            ->assertDontSee('Server data mati, hubungi IT.');
    }

    public function test_login_page_says_who_resets_passwords(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('Lupa kata sandi? Hubungi Admin.');
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function makeDevice(string $identifier): Device
    {
        $device = Device::query()->create([
            'identifier' => $identifier,
            'name' => $identifier,
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
        ]);
        $device->channels()->create(['key' => 'in', 'label' => 'S1', 'type' => 'analog', 'unit' => 'bar', 'settings' => []]);

        return $device->fresh();
    }
}
