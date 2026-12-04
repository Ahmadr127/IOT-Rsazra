<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View|RedirectResponse
    {
        if (User::query()->exists()) {
            return redirect()->route('login')->with('status', 'registration-closed');
        }

        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        if (User::query()->exists()) {
            return redirect()->route('login')->with('status', 'registration-closed');
        }

        $request->validate([
            'username' => ['required', 'string', 'lowercase', 'alpha_dash:ascii', 'max:64', 'unique:users,username'],
            'password' => ['required', 'string'],
        ]);

        $user = DB::transaction(function () use ($request): ?User {
            DB::statement('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');

            if (User::query()->exists()) {
                return null;
            }

            $user = new User([
                'name' => $request->username,
                'username' => $request->username,
                'password' => Hash::make($request->password),
            ]);
            $user->role = User::ROLE_ADMIN;
            $user->save();

            return $user;
        });

        if (! $user) {
            return redirect()->route('login')->with('status', 'registration-closed');
        }

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }
}
