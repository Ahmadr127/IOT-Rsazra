<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Plain cookie set by the browser (layouts/partials/viewer-timezone).
        $middleware->encryptCookies(except: [App\Http\Middleware\UseViewerTimezone::COOKIE]);
        $middleware->web(append: [
            App\Http\Middleware\UseViewerTimezone::class,
            // Disabled accounts and admin-reset passwords (forced change).
            App\Http\Middleware\EnsureAccountUsable::class,
        ]);
        $middleware->alias([
            'permission' => App\Http\Middleware\RequirePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
