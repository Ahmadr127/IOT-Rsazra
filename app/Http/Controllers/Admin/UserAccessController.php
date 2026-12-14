<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserAccessController extends Controller
{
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
}
