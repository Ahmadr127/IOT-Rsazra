<?php

namespace App\Http\Middleware;

use Closure;
use DateTimeZone;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Shows times in the viewer's own timezone. The browser reports it in a
// cookie (layouts/partials/viewer-timezone); without one, or with a name PHP
// does not know, pages keep the app.display_timezone fallback (WIB).
class UseViewerTimezone
{
    public const COOKIE = 'tz';

    public function handle(Request $request, Closure $next): Response
    {
        $tz = $request->cookie(self::COOKIE);

        if (is_string($tz) && in_array($tz, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            config(['app.display_timezone' => $tz]);
        }

        return $next($request);
    }
}
