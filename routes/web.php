<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Admin\UserAccessController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('dashboard');
})->middleware('auth');

Route::get('/dashboard', DashboardController::class)->middleware('auth')->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/devices', [DeviceController::class, 'index'])->middleware('permission:devices.view')->name('devices.index');
    Route::get('/devices/create', [DeviceController::class, 'create'])->middleware('permission:devices.manage')->name('devices.create');
    Route::post('/devices', [DeviceController::class, 'store'])->middleware('permission:devices.manage')->name('devices.store');
    Route::get('/devices/{device}', [DeviceController::class, 'show'])->middleware('permission:devices.view')->name('devices.show');
    Route::get('/devices/{device}/edit', [DeviceController::class, 'edit'])->middleware('permission:devices.manage')->name('devices.edit');
    Route::put('/devices/{device}', [DeviceController::class, 'update'])->middleware('permission:devices.manage')->name('devices.update');
    Route::patch('/devices/{device}/status', [DeviceController::class, 'updateStatus'])->middleware('permission:devices.manage')->name('devices.status.update');
    Route::put('/devices/{device}/rules', [DeviceController::class, 'updateRules'])->middleware('permission:devices.manage')->name('devices.rules.update');
    Route::post('/devices/{device}/credentials/regenerate', [DeviceController::class, 'regenerateCredential'])->middleware('permission:devices.manage')->name('devices.credentials.regenerate');

    Route::get('/settings', [SettingsController::class, 'edit'])->middleware('permission:devices.manage')->name('settings.edit');
    Route::put('/settings', [SettingsController::class, 'update'])->middleware('permission:devices.manage')->name('settings.update');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'permission:users.manage'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users', [UserAccessController::class, 'index'])->name('users.index');
    Route::post('/users', [UserAccessController::class, 'store'])->name('users.store');
    Route::patch('/users/{user}/role', [UserAccessController::class, 'updateRole'])->name('users.role.update');
});

require __DIR__.'/auth.php';
