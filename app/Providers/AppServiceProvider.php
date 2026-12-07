<?php

namespace App\Providers;

use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Settings::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // $time->inDisplayTz()->format(...) shows a stored UTC time in the viewer's
        // timezone (set per request by UseViewerTimezone; WIB when unknown).
        Carbon::macro('inDisplayTz', function () {
            /** @var Carbon $this */
            return $this->copy()->setTimezone(config('app.display_timezone'));
        });
    }
}
