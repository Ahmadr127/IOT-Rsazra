<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\UserAccessController;
use App\Models\DeviceEvent;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

// Pengguna: usernames only, admin password reset with forced change at the
// next login, deleting accounts (not self, not the last admin).
class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    // --- Usernames only ----------------------------------------------------

    public function test_ui_shows_usernames(): void
    {
        $admin = $this->user(User::ROLE_ADMIN, ['username' => 'admin', 'name' => 'Nama Lama']);
        User::factory()->create(['username' => 'budi', 'name' => 'Budi Lama']);

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('budi')
            ->assertSee('<span class="hidden sm:inline">admin</span>', false)
            ->assertDontSee('Nama Lama')
            ->assertDontSee('Budi Lama')
            ->assertDontSee('Nama lengkap');

        $this->actingAs($admin)->get('/profile')->assertOk()->assertDontSee('Nama lengkap');
    }

    public function test_alarm_acknowledge_stores_username(): void
    {
        $operator = $this->user(User::ROLE_OPERATOR, ['username' => 'budi', 'name' => 'Budi Lama']);
        $device = $this->makeDevice('dev-a');
        $event = $this->alarmEvent($device);

        $this->actingAs($operator)->postJson(route('alarms.acknowledge', $event))->assertOk();

        $this->assertSame('budi', $event->fresh()->acknowledged_by_name);
        $this->actingAs($operator)->get(route('devices.show', $device))->assertSee('Ditangani budi');
    }

    public function test_only_admins_manage_users(): void
    {
        $target = $this->user(User::ROLE_VIEWER);

        foreach ([User::ROLE_OPERATOR, User::ROLE_VIEWER] as $role) {
            $actor = $this->user($role);
            $this->actingAs($actor)->get(route('admin.users.edit', $target))->assertForbidden();
            $this->actingAs($actor)->put(route('admin.users.password.reset', $target), [
                'password' => 'sementara1', 'password_confirmation' => 'sementara1', 'must_change_password' => '1',
            ])->assertForbidden();
            $this->actingAs($actor)->delete(route('admin.users.destroy', $target))->assertForbidden();
        }

        $this->assertNotNull($target->fresh());
        $this->assertFalse($target->fresh()->must_change_password);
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

    // --- Hapus pengguna ---------------------------------------------------

    public function test_admin_deletes_user_from_list(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_OPERATOR, ['username' => 'budi']);

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('Hapus')
            ->assertSee('onsubmit="return confirm(', false)
            ->assertSee('Hapus pengguna budi? Tindakan ini tidak bisa dibatalkan.');
        $this->actingAs($admin)->get(route('admin.users.edit', $user))->assertOk()
            ->assertSee('Hapus pengguna</button>', false);

        $this->actingAs($admin)->from(route('admin.users.edit', $user))
            ->delete(route('admin.users.destroy', $user))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.users.index'));

        $this->assertNull($user->fresh());
        $this->actingAs($admin)->get(route('admin.users.index'))->assertSee('Pengguna budi berhasil dihapus.');

        // The deleted account cannot log in.
        $this->post('/logout');
        $this->post('/login', ['username' => 'budi', 'password' => 'password']);
        $this->assertGuest();
    }

    public function test_admin_cannot_delete_self(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $this->user(User::ROLE_ADMIN);

        $this->actingAs($admin)->from(route('admin.users.index'))
            ->delete(route('admin.users.destroy', $admin))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors(['delete' => UserAccessController::CANNOT_DELETE_SELF_MESSAGE]);

        $this->assertNotNull($admin->fresh());
        $this->assertAuthenticatedAs($admin);

        // No delete button for one's own account.
        $this->actingAs($admin)->get(route('admin.users.edit', $admin))->assertOk()
            ->assertSee('Anda tidak dapat menghapus akun Anda sendiri.')
            ->assertDontSee('Hapus pengguna</button>', false);
    }

    public function test_last_admin_cannot_be_deleted(): void
    {
        // Through the page the acting admin is always a second admin, so check
        // the guard the delete uses: $target is the only admin.
        $target = $this->user(User::ROLE_ADMIN);
        $this->user(User::ROLE_OPERATOR);

        try {
            DB::transaction(fn () => User::ensureNotLastAdmin($target->fresh(), 'delete'));
            $this->fail('Deleting the last admin was allowed.');
        } catch (ValidationException $e) {
            $this->assertSame([User::LAST_ADMIN_MESSAGE], $e->errors()['delete']);
        }

        // With a second admin, that admin can delete $target.
        $other = $this->user(User::ROLE_ADMIN);
        $this->actingAs($other)->delete(route('admin.users.destroy', $target))->assertSessionHasNoErrors();
        $this->assertNull($target->fresh());

        // $other is now the last admin: the guard refuses again.
        $this->expectException(ValidationException::class);
        DB::transaction(fn () => User::ensureNotLastAdmin($other->fresh(), 'delete'));
    }

    public function test_deleted_users_sessions_end(): void
    {
        config(['session.driver' => 'database']);
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_VIEWER);
        $other = $this->user(User::ROLE_VIEWER);
        $this->fakeSession('sess-user-1', $user);
        $this->fakeSession('sess-user-2', $user);
        $this->fakeSession('sess-other', $other);

        $this->actingAs($admin)->delete(route('admin.users.destroy', $user))->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_alarm_history_keeps_name_of_deleted_user(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $operator = $this->user(User::ROLE_OPERATOR, ['username' => 'budi']);
        $device = $this->makeDevice('dev-a');
        $event = $this->alarmEvent($device);
        $this->actingAs($operator)->postJson(route('alarms.acknowledge', $event))->assertOk();

        $this->actingAs($admin)->delete(route('admin.users.destroy', $operator))->assertSessionHasNoErrors();

        $event->refresh();
        $this->assertNull($event->acknowledged_by);
        $this->assertSame('budi', $event->acknowledged_by_name);
        $this->assertNotNull($event->acknowledged_at);
        $this->actingAs($admin)->get(route('devices.show', $device))->assertSee('Ditangani budi');
    }

    public function test_user_with_usb_install_history_can_be_deleted(): void
    {
        $admin = $this->user(User::ROLE_ADMIN);
        $user = $this->user(User::ROLE_OPERATOR);
        $agentId = DB::table('usb_agents')->insertGetId(array_merge(
            $this->usbAgentRow(), ['created_at' => now(), 'updated_at' => now()],
        ));
        $intentId = DB::table('usb_install_intents')->insertGetId(array_merge(
            $this->usbIntentRow(), ['usb_agent_id' => $agentId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()],
        ));

        $this->actingAs($admin)->delete(route('admin.users.destroy', $user))->assertSessionHasNoErrors();

        $this->assertNull($user->fresh());
        $this->assertNull(DB::table('usb_install_intents')->where('id', $intentId)->value('user_id'));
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

    /** @return array<string, mixed> */
    private function usbAgentRow(): array
    {
        return ['identifier' => 'agent-test', 'name' => 'PC test', 'token_hash' => str_repeat('a', 64)];
    }

    /** @return array<string, mixed> */
    private function usbIntentRow(): array
    {
        return ['port' => 'COM3', 'name' => 'Ruang server', 'status' => 'done', 'expires_at' => now()->addHour()];
    }

    private function alarmEvent(Device $device): DeviceEvent
    {
        return $device->events()->create([
            'event_type' => 'ALARM', 'state' => 'ALARM', 'details' => 'INLET 31.20 °C',
            'values' => ['in' => 31.2], 'received_at' => now(),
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
