<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Admin\UserAccessController;
use App\Http\Controllers\AgentFirmwareController;
use App\Http\Controllers\LiveController;
use App\Http\Controllers\AlarmController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\SensorCardController;
use App\Http\Controllers\SensorTypeController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SimsController;
use App\Http\Controllers\UsbBrowserController;
use App\Http\Controllers\UsbController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('dashboard');
})->middleware('auth');

Route::get('/dashboard', DashboardController::class)->middleware('auth')->name('dashboard');

// A lobby entry is deleted when its board is registered, re-announces
// with a new claim or goes unheard for a day. A page still listing it
// (opened earlier, or in a background tab) must not end in a bare 404.
$pendingGone = fn () => redirect()->route('devices.index')->with('status', 'pending-gone');

Route::middleware('auth')->group(function () use ($pendingGone) {
    Route::get('/devices', [DeviceController::class, 'index'])->middleware('permission:devices.view')->name('devices.index');
    Route::get('/devices/pending/{pending}/register', [DeviceController::class, 'adoptForm'])->middleware('permission:devices.manage')->name('devices.register.create')->missing($pendingGone);
    Route::post('/devices/pending/{pending}/register', [DeviceController::class, 'adopt'])->middleware('permission:devices.manage')->name('devices.register.store')->missing($pendingGone);
    // Old URL from before the rename. 307 keeps POST + form data, so a tab
    // opened on the old page can still submit.
    Route::redirect('/devices/pending/{pending}/adopt', '/devices/pending/{pending}/register', 307);
    Route::get('/devices/pending/{pending}/detection', [DeviceController::class, 'pendingDetection'])->middleware('permission:devices.manage')->name('devices.pending.detection')->missing(fn () => response()->json(['gone' => true], 404));
    Route::patch('/devices/pending/{pending}/ignore', [DeviceController::class, 'ignore'])->middleware('permission:devices.manage')->name('devices.pending.ignore')->missing($pendingGone);
    Route::get('/devices/{device}', [DeviceController::class, 'show'])->middleware('permission:devices.view')->name('devices.show');
    Route::put('/devices/{device}/chart-settings', [DeviceController::class, 'updateChartSettings'])->middleware('permission:charts.manage')->name('devices.chart-settings.update');
    Route::delete('/devices/{device}/chart-settings', [DeviceController::class, 'resetChartSettings'])->middleware('permission:charts.manage')->name('devices.chart-settings.reset');
    Route::put('/devices/{device}/cards/{key}', [SensorCardController::class, 'update'])->middleware('permission:charts.manage')->name('devices.card-settings.update');
    Route::delete('/devices/{device}/cards/{key}', [SensorCardController::class, 'reset'])->middleware('permission:charts.manage')->name('devices.card-settings.reset');
    Route::get('/devices/{device}/detection', [DeviceController::class, 'detection'])->middleware('permission:devices.manage')->name('devices.detection');
    Route::get('/devices/{device}/edit', [DeviceController::class, 'edit'])->middleware('permission:devices.manage')->name('devices.edit');
    Route::put('/devices/{device}', [DeviceController::class, 'update'])->middleware('permission:devices.manage')->name('devices.update');
    Route::patch('/devices/{device}/status', [DeviceController::class, 'updateStatus'])->middleware('permission:devices.manage')->name('devices.status.update');
    Route::delete('/devices/{device}', [DeviceController::class, 'destroy'])->middleware('permission:devices.manage')->name('devices.destroy');
    Route::post('/devices/{device}/release', [DeviceController::class, 'release'])->middleware('permission:devices.manage')->name('devices.release');
    Route::get('/devices/{device}/sims', [SimsController::class, 'edit'])->middleware('permission:devices.manage')->name('devices.sims.edit');
    Route::put('/devices/{device}/sims', [SimsController::class, 'update'])->middleware('permission:devices.manage')->name('devices.sims.update');
    Route::post('/devices/{device}/sims/test', [SimsController::class, 'test'])->middleware(['permission:devices.manage', 'throttle:6,1'])->name('devices.sims.test');

    Route::middleware('permission:devices.manage')->prefix('usb')->name('usb.')->group(function () {
        Route::get('/', [UsbController::class, 'index'])->name('index');
        Route::post('/agents', [UsbController::class, 'store'])->name('agents.store');
        Route::post('/agents/{agent}/token', [UsbController::class, 'regenerate'])->name('agents.token');
        Route::delete('/agents/{agent}', [UsbController::class, 'destroy'])->name('agents.destroy');
        Route::post('/agents/{agent}/install', [UsbController::class, 'install'])->name('install');
        Route::post('/agents/{agent}/install-register', [UsbController::class, 'installAndRegister'])->name('install-register');
        Route::post('/agents/{agent}/install-all', [UsbController::class, 'installAll'])->name('install-all');
        Route::post('/agents/{agent}/probe', [UsbController::class, 'probe'])->name('probe');

        // Flashing from the admin's own browser. Admins only: the page gets the
        // Wi-Fi and lobby passwords to write them to the board.
        Route::middleware('permission:users.manage')->prefix('browser')->name('browser.')->group(function () {
            Route::post('/identify', [UsbBrowserController::class, 'identify'])->name('identify');
            Route::post('/start', [UsbBrowserController::class, 'start'])->name('start');
            Route::get('/firmware', [UsbBrowserController::class, 'firmware'])->name('firmware');
            Route::post('/diagnosis', [UsbBrowserController::class, 'diagnosis'])->name('diagnosis');
            Route::get('/installs/{intent}', [UsbBrowserController::class, 'show'])->name('show');
            Route::post('/installs/{intent}/flashed', [UsbBrowserController::class, 'flashed'])->name('flashed');
            Route::post('/installs/{intent}/failed', [UsbBrowserController::class, 'failed'])->name('failed');
        });
    });

    Route::get('/live', LiveController::class)->middleware('permission:devices.view')->name('live');

    Route::get('/alarms/banner', [AlarmController::class, 'banner'])->middleware('permission:devices.view')->name('alarms.banner');
    Route::post('/alarms/{event}/acknowledge', [AlarmController::class, 'acknowledge'])->middleware('permission:alarms.acknowledge')->name('alarms.acknowledge');

    Route::resource('sensor-types', SensorTypeController::class)->except('show')->middleware('permission:devices.manage');

    Route::get('/settings',[SettingsController::class, 'edit'])->middleware('permission:devices.manage')->name('settings.edit');
    Route::put('/settings', [SettingsController::class, 'update'])->middleware('permission:devices.manage')->name('settings.update');
    Route::post('/settings/sims/test-all', [SimsController::class, 'testAll'])->middleware(['permission:devices.manage', 'throttle:6,1'])->name('settings.sims.test-all');
    Route::post('/settings/wifi/reveal-password', [SettingsController::class, 'revealWifiPassword'])->middleware('permission:users.manage')->name('settings.wifi.reveal');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'permission:users.manage'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users', [UserAccessController::class, 'index'])->name('users.index');
    Route::post('/users', [UserAccessController::class, 'store'])->name('users.store');
    Route::get('/users/{user}/edit', [UserAccessController::class, 'edit'])->name('users.edit');
    Route::patch('/users/{user}/role', [UserAccessController::class, 'updateRole'])->name('users.role.update');
    Route::put('/users/{user}/password', [UserAccessController::class, 'resetPassword'])->name('users.password.reset');
    Route::delete('/users/{user}', [UserAccessController::class, 'destroy'])->name('users.destroy');
});

// USB agents download the firmware with their own token (no browser login).
Route::get('/agent-api/firmware', AgentFirmwareController::class)->middleware('throttle:30,1')->name('agent-api.firmware');

require __DIR__.'/auth.php';
