<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every web request of a logged-in user:
 * - a disabled account is logged out on its next request (any session);
 * - an account whose password an admin reset must set its own password
 *   before it can use anything else (logout and that page stay open).
 */
class EnsureAccountUsable
{
    /** Routes a user who must change their password can still reach. */
    private const PASSWORD_CHANGE_ROUTES = ['password.change', 'password.change.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = Auth::guard('web')->user();

        if (! $user) {
            return $next($request);
        }

        if (! $user->isActive()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => User::DISABLED_MESSAGE], 401);
            }

            return redirect()->route('login')->withErrors(['username' => User::DISABLED_MESSAGE]);
        }

        if ($user->must_change_password && ! $request->routeIs(self::PASSWORD_CHANGE_ROUTES)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Ganti kata sandi Anda terlebih dahulu.'], 403);
            }

            return redirect()->route('password.change');
        }

        return $next($request);
    }
}
