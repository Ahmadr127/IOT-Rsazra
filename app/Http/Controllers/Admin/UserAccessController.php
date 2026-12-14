<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserAccessController extends Controller
{
    public const CANNOT_DELETE_SELF_MESSAGE = 'Anda tidak dapat menghapus akun Anda sendiri.';

    public function index(): View
    {
        return view('admin.users.index', [
            'users' => User::query()->orderBy('username')->paginate(20),
        ]);
    }

    public function store(): RedirectResponse
    {
        $validated = request()->validate([
            'username' => ['required', 'string', 'lowercase', 'alpha_dash:ascii', 'max:64', 'unique:users,username'],
            'password' => ['required', 'string'],
            'role' => ['required', 'string', Rule::in(User::ROLES)],
        ]);

        $user = new User([
            'name' => $validated['username'],
            'username' => $validated['username'],
            'password' => Hash::make($validated['password']),
        ]);
        $user->role = $validated['role'];
        $user->save();

        return back()->with('status', 'user-created');
    }

    public function edit(User $user): View
    {
        return view('admin.users.edit', ['user' => $user]);
    }

    public function updateRole(User $user): RedirectResponse
    {
        $validated = request()->validate([
            'role' => ['required', 'string', Rule::in(User::ROLES)],
        ]);

        DB::transaction(function () use ($user, $validated): void {
            $target = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($validated['role'] !== User::ROLE_ADMIN) {
                User::ensureNotLastAdmin($target, 'role');
            }

            $target->role = $validated['role'];
            $target->save();
        });

        return back()->with('status', 'role-updated');
    }

    /** Admin sets a temporary password; the user's other logins end. */
    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validateWithBag('resetPassword', [
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'must_change_password' => ['nullable', 'boolean'],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'must_change_password' => $request->boolean('must_change_password'),
        ])->save();

        // An admin resetting their own password keeps this session.
        $user->endSessions($request->user()->is($user) ? $request->session()->getId() : null);

        return redirect()->route('admin.users.edit', $user)->with('status', 'password-reset');
    }

    /** Hapus pengguna: their logins end; ALARM history keeps the stored name. */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($request->user()->is($user)) {
            throw ValidationException::withMessages(['delete' => self::CANNOT_DELETE_SELF_MESSAGE]);
        }

        DB::transaction(function () use ($user): void {
            $target = User::query()->lockForUpdate()->findOrFail($user->id);
            User::ensureNotLastAdmin($target, 'delete');
            $target->endSessions();
            // device_events.acknowledged_by and usb_install_intents.user_id
            // are nullOnDelete; acknowledged_by_name keeps the username.
            $target->delete();
        });

        return redirect()->route('admin.users.index')
            ->with('status', 'user-deleted')
            ->with('deletedUsername', $user->username);
    }
}
