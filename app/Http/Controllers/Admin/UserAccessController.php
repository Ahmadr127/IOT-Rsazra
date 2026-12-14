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
    public const CANNOT_DISABLE_SELF_MESSAGE = 'Anda tidak dapat menonaktifkan akun Anda sendiri.';

    public function index(): View
    {
        return view('admin.users.index', [
            'users' => User::query()->orderBy('username')->paginate(20),
        ]);
    }

    public function store(): RedirectResponse
    {
        $validated = request()->validate([
            'full_name' => ['nullable', 'string', 'max:255'],
            'username' => ['required', 'string', 'lowercase', 'alpha_dash:ascii', 'max:64', 'unique:users,username'],
            'password' => ['required', 'string'],
            'role' => ['required', 'string', Rule::in(User::ROLES)],
        ]);

        $user = new User([
            'name' => $validated['username'],
            'full_name' => self::cleanName($validated['full_name'] ?? null),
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

    public function update(User $user): RedirectResponse
    {
        $validated = request()->validate([
            'full_name' => ['nullable', 'string', 'max:255'],
        ]);

        $user->full_name = self::cleanName($validated['full_name'] ?? null);
        $user->save();

        return redirect()->route('admin.users.edit', $user)->with('status', 'user-updated');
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

    /** Nonaktifkan / Aktifkan: a disabled account cannot log in and its sessions end. */
    public function updateStatus(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'active' => ['required', 'boolean'],
        ]);
        $activate = (bool) $validated['active'];

        if (! $activate && $request->user()->is($user)) {
            throw ValidationException::withMessages(['status' => self::CANNOT_DISABLE_SELF_MESSAGE]);
        }

        $disabled = DB::transaction(function () use ($user, $activate): bool {
            $target = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($activate) {
                $target->disabled_at = null;
                $target->save();

                return false;
            }

            if (! $target->isActive()) {
                return false;
            }

            User::ensureNotLastAdmin($target, 'status');
            $target->disabled_at = now();
            $target->save();

            return true;
        });

        if ($disabled) {
            $user->refresh()->endSessions();
        }

        return back()->with('status', $activate ? 'user-enabled' : 'user-disabled');
    }

    private static function cleanName(?string $name): ?string
    {
        $name = trim((string) $name);

        return $name === '' ? null : $name;
    }
}
