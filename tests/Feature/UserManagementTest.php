<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\UserAccessController;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

// Pengguna: full name shown in the UI, admin password reset with forced
// change at next login, disable/enable accounts, last-active-admin guard.
class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    // --- Nama lengkap ---------------------------------------------------

    public function test_display_name_falls_back_to_username(): void
    {
        $user = User::factory()->create(['username' => 'budi', 'full_name' => null]);
        $this->assertSame('budi', $user->display_name);

        $user->full_name = '  ';
        $this->assertSame('budi', $user->display_name);

        $user->full_name = 'Budi Santoso';
        $this->assertSame('Budi Santoso', $user->display_name);
    }

    public function test_admin_creates_user_with_full_name(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'full_name' => 'Siti Aminah',
            'username' => 'siti',
            'password' => 'rahasia123',
            'role' => User::ROLE_OPERATOR,
        ])->assertSessionHasNoErrors();

        $user = User::query()->where('username', 'siti')->firstOrFail();
        $this->assertSame('Siti Aminah', $user->full_name);
        $this->assertTrue($user->isActive());
        $this->assertFalse($user->must_change_password);
    }

    public function test_admin_edits_full_name(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $user = User::factory()->create(['username' => 'budi', 'full_name' => null]);

        $this->actingAs($admin)->get(route('admin.users.edit', $user))->assertOk()
            ->assertSee('Nama lengkap')
            ->assertSee('Atur ulang kata sandi')
            ->assertSee('Wajib ganti kata sandi saat login berikutnya');

        $this->actingAs($admin)->patch(route('admin.users.update', $user), ['full_name' => ' Budi Santoso '])
            ->assertRedirect(route('admin.users.edit', $user));
        $this->assertSame('Budi Santoso', $user->fresh()->full_name);

        // Emptying it goes back to the username.
        $this->actingAs($admin)->patch(route('admin.users.update', $user), ['full_name' => '']);
        $this->assertNull($user->fresh()->full_name);
    }

    public function test_full_name_shows_in_users_list_and_top_bar(): void
    {
        $admin = $this->user(User::ROLE_ADMIN, ['username' => 'admin', 'full_name' => 'Dewi Lestari']);
        User::factory()->create(['username' => 'budi', 'full_name' => 'Budi Santoso']);

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('Budi Santoso')
            ->assertSee('@budi')
            ->assertSee('<span class="hidden sm:inline">Dewi Lestari</span>', false);
    }

    public function test_alarm_acknowledge_stores_full_name(): void
    {
        $operator = $this->user(User::ROLE_OPERATOR, ['username' => 'budi', 'full_name' => 'Budi Santoso']);
        $device = $this->makeDevice('dev-a');
        $event = $device->events()->create([
            'event_type' => 'ALARM', 'state' => 'ALARM', 'details' => 'INLET 31.20 °C',
            'values' => ['in' => 31.2], 'received_at' => now(),
        ]);

        $this->actingAs($operator)->postJson(route('alarms.acknowledge', $event))->assertOk();

        $this->assertSame('Budi Santoso', $event->fresh()->acknowledged_by_name);
        $this->actingAs($operator)->get(route('devices.show', $device))->assertSee('Ditangani Budi Santoso');
    }

    public function test_user_edits_own_full_name_on_profile(): void
    {
        $user = $this->user(User::ROLE_VIEWER, ['username' => 'budi']);

        $this->actingAs($user)->patch('/profile', ['full_name' => 'Budi Santoso', 'username' => 'budi'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Budi Santoso', $user->fresh()->display_name);
    }

    public function test_only_admins_manage_users(): void
    {
        $target = $this->user(User::ROLE_VIEWER);

        foreach ([User::ROLE_OPERATOR, User::ROLE_VIEWER] as $role) {
            $actor = $this->user($role);
            $this->actingAs($actor)->get(route('admin.users.edit', $target))->assertForbidden();
            $this->actingAs($actor)->patch(route('admin.users.update', $target), ['full_name' => 'X'])->assertForbidden();
            $this->actingAs($actor)->put(route('admin.users.password.reset', $target), [
                'password' => 'sementara1', 'password_confirmation' => 'sementara1', 'must_change_password' => '1',
            ])->assertForbidden();
            $this->actingAs($actor)->patch(route('admin.users.status.update', $target), ['active' => '0'])->assertForbidden();
        }

        $this->assertTrue($target->fresh()->isActive());
        $this->assertNull($target->fresh()->full_name);
    }

    // --- Atur ulang kata sandi --------------------------------------------

    public function test_admin_resets_password_and_user_must_change_it_at_next_login(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_OPERATOR, ['username' => 'budi']);

        $this->actingAs($admin)->put(route('admin.users.password.reset', $user), [
            'password' => 'sementara1',
            'password_confirmation' => 'sementara1',
            'must_change_password' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.users.edit', $user));

        $user->refresh();
        $this->assertTrue($user->must_change_password);
        $this->assertTrue(Hash::check('sementara1', $user->password));

        $this->post('/logout');
        $this->post('/login', ['username' => 'budi', 'password' => 'sementara1'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);

        // Every page sends the user to the change-password page.
        $this->get(route('dashboard'))->assertRedirect(route('password.change'));
        $this->get(route('devices.index'))->assertRedirect(route('password.change'));
        $this->getJson(route('alarms.banner'))->assertForbidden();
        $this->get(route('password.change'))->assertOk()
            ->assertSee('Ganti kata sandi')
            ->assertSee('Kata sandi sementara');

        // Wrong temporary password, too short, mismatched confirmation.
        $this->put(route('password.change.update'), ['current_password' => 'salah', 'password' => 'barubaru1', 'password_confirmation' => 'barubaru1'])
            ->assertSessionHasErrors('current_password');
        $this->put(route('password.change.update'), ['current_password' => 'sementara1', 'password' => 'pendek', 'password_confirmation' => 'pendek'])
            ->assertSessionHasErrors('password');
        $this->put(route('password.change.update'), ['current_password' => 'sementara1', 'password' => 'barubaru1', 'password_confirmation' => 'lainlain1'])
            ->assertSessionHasErrors('password');
        $this->assertTrue($user->fresh()->must_change_password);

        $this->put(route('password.change.update'), ['current_password' => 'sementara1', 'password' => 'barubaru1', 'password_confirmation' => 'barubaru1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/dashboard');

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check('barubaru1', $user->password));
        $this->get(route('dashboard'))->assertOk();
        // The page is not needed any more.
        $this->get(route('password.change'))->assertRedirect(route('dashboard'));
    }

    public function test_user_who_must_change_password_can_still_log_out(): void
    {
        $user = $this->user(User::ROLE_VIEWER, ['must_change_password' => true]);

        $this->actingAs($user)->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_reset_without_forced_change_leaves_flag_off(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_VIEWER);

        $this->actingAs($admin)->put(route('admin.users.password.reset', $user), [
            'password' => 'sementara1',
            'password_confirmation' => 'sementara1',
            'must_change_password' => '0',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk();
    }

    public function test_reset_password_needs_confirmation_and_min_length(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_VIEWER);
        $hash = $user->password;

        $this->actingAs($admin)->put(route('admin.users.password.reset', $user), [
            'password' => 'sementara1', 'password_confirmation' => 'beda12345', 'must_change_password' => '1',
        ])->assertSessionHasErrorsIn('resetPassword', 'password');

        $this->actingAs($admin)->put(route('admin.users.password.reset', $user), [
            'password' => 'pendek', 'password_confirmation' => 'pendek', 'must_change_password' => '1',
        ])->assertSessionHasErrorsIn('resetPassword', 'password');

        $this->assertSame($hash, $user->fresh()->password);
        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_reset_password_ends_the_users_other_sessions(): void
    {
        config(['session.driver' => 'database']);
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_VIEWER);
        $other = $this->user(User::ROLE_VIEWER);
        $this->fakeSession('sess-user-1', $user);
        $this->fakeSession('sess-user-2', $user);
        $this->fakeSession('sess-other', $other);
        $token = $user->remember_token;

        $this->actingAs($admin)->put(route('admin.users.password.reset', $user), [
            'password' => 'sementara1', 'password_confirmation' => 'sementara1', 'must_change_password' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
        $this->assertNotSame($token, $user->fresh()->remember_token);
    }

    // --- Nonaktifkan / Aktifkan -----------------------------------------

    public function test_disabled_user_cannot_log_in(): void
    {
        $this->user(User::ROLE_VIEWER, ['username' => 'budi', 'disabled_at' => now()]);

        $this->from('/login')->post('/login', ['username' => 'budi', 'password' => 'password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['username' => User::DISABLED_MESSAGE]);
        $this->assertGuest();

        // A wrong password still gets the generic message (no account hint).
        $this->from('/login')->post('/login', ['username' => 'budi', 'password' => 'salah'])
            ->assertSessionHasErrors(['username' => trans('auth.failed')]);
    }

    public function test_admin_disables_user_and_existing_session_ends(): void
    {
        config(['session.driver' => 'database']);
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_OPERATOR, ['full_name' => 'Budi Santoso']);
        $this->fakeSession('sess-budi', $user);

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('Nonaktifkan')
            ->assertSee('onsubmit="return confirm(', false);

        $this->actingAs($admin)->from(route('admin.users.index'))
            ->patch(route('admin.users.status.update', $user), ['active' => '0'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.users.index'));

        $user->refresh();
        $this->assertFalse($user->isActive());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());

        $this->actingAs($admin)->get(route('admin.users.index'))->assertSee('NONAKTIF')->assertSee('Aktifkan');
    }

    public function test_disabled_user_is_logged_out_on_next_request(): void
    {
        $user = $this->user(User::ROLE_VIEWER);
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $user->forceFill(['disabled_at' => now()])->save();

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['username' => User::DISABLED_MESSAGE]);
        $this->assertGuest();
    }

    public function test_disabled_user_gets_401_on_json_requests(): void
    {
        $user = $this->user(User::ROLE_VIEWER, ['disabled_at' => now()]);

        $this->actingAs($user)->getJson(route('alarms.banner'))
            ->assertUnauthorized()
            ->assertJson(['message' => User::DISABLED_MESSAGE]);
        $this->assertGuest();
    }

    public function test_admin_enables_user_again(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_VIEWER, ['username' => 'budi', 'disabled_at' => now()]);

        $this->actingAs($admin)->patch(route('admin.users.status.update', $user), ['active' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->isActive());

        $this->post('/logout');
        $this->post('/login', ['username' => 'budi', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_admin_cannot_disable_self(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->user(User::ROLE_ADMIN);

        $this->actingAs($admin)->from(route('admin.users.index'))
            ->patch(route('admin.users.status.update', $admin), ['active' => '0'])
            ->assertSessionHasErrors(['status' => UserAccessController::CANNOT_DISABLE_SELF_MESSAGE]);

        $this->assertTrue($admin->fresh()->isActive());
        $this->assertAuthenticatedAs($admin);

        // No button for one's own account.
        $this->actingAs($admin)->get(route('admin.users.edit', $admin))->assertOk()
            ->assertSee('Anda tidak dapat menonaktifkan akun Anda sendiri.')
            ->assertDontSee('Nonaktifkan akun');
    }

    // --- Last active admin -----------------------------------------------

    public function test_admin_can_disable_another_admin_while_one_active_admin_remains(): void
    {
        $actor = $this->user(User::ROLE_ADMIN);
        $other = $this->user(User::ROLE_ADMIN);

        $this->actingAs($actor)->patch(route('admin.users.status.update', $other), ['active' => '0'])
            ->assertSessionHasNoErrors();
        $this->assertFalse($other->fresh()->isActive());
    }

    public function test_guard_counts_only_active_admins(): void
    {
        $active = $this->user(User::ROLE_ADMIN);
        $this->user(User::ROLE_ADMIN, ['disabled_at' => now()]);

        // A disabled admin does not count: $active is the last active admin.
        $this->actingAs($active)->from(route('admin.users.index'))
            ->patch(route('admin.users.role.update', $active), ['role' => User::ROLE_VIEWER])
            ->assertSessionHasErrors(['role' => User::LAST_ADMIN_MESSAGE]);
        $this->assertSame(User::ROLE_ADMIN, $active->fresh()->role);

        $this->actingAs($active)->from('/profile')
            ->delete('/profile', ['password' => 'password'])
            ->assertSessionHasErrorsIn('userDeletion', ['password' => User::LAST_ADMIN_MESSAGE]);
        $this->assertNotNull($active->fresh());
    }

    public function test_disabling_the_last_active_admin_is_refused(): void
    {
        // Through the page the acting admin is always a second active admin,
        // so check the guard itself: only $target is active, the rest disabled.
        $target = $this->user(User::ROLE_ADMIN);
        $this->user(User::ROLE_ADMIN, ['disabled_at' => now()]);

        try {
            DB::transaction(fn () => User::ensureNotLastAdmin($target->fresh(), 'status'));
            $this->fail('Disabling the last active admin was allowed.');
        } catch (ValidationException $e) {
            $this->assertSame([User::LAST_ADMIN_MESSAGE], $e->errors()['status']);
        }

        // With a second active admin it passes.
        $this->user(User::ROLE_ADMIN);
        DB::transaction(fn () => User::ensureNotLastAdmin($target->fresh(), 'status'));
        $this->addToAssertionCount(1);
    }

    public function test_disabled_admin_can_lose_admin_role(): void
    {
        $active = $this->user(User::ROLE_ADMIN);
        $disabled = $this->user(User::ROLE_ADMIN, ['disabled_at' => now()]);

        $this->actingAs($active)->patch(route('admin.users.role.update', $disabled), ['role' => User::ROLE_VIEWER])
            ->assertSessionHasNoErrors();
        $this->assertSame(User::ROLE_VIEWER, $disabled->fresh()->role);
    }

    // --- helpers --------------------------------------------------------

    /** @param array<string, mixed> $attributes */
    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge(['role' => $role], $attributes));
    }

    private function fakeSession(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->getTimestamp(),
        ]);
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
        $device->channels()->create(['key' => 'in', 'label' => 'INLET', 'type' => 'analog', 'unit' => '°C', 'settings' => []]);

        return $device->fresh();
    }
}
