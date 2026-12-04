<?php

use App\Http\Controllers\Api\Devices\EventController;
use App\Http\Controllers\Api\Devices\HeartbeatController;
use App\Http\Controllers\Api\Devices\TelemetryController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/devices/{identifier}/heartbeat', [HeartbeatController::class, 'store'])
    ->where('identifier', '[A-Za-z0-9_-]{1,100}')
    ->middleware('device.auth')
    ->name('api.devices.heartbeat');

Route::post('/v1/devices/{identifier}/events', [EventController::class, 'store'])
    ->where('identifier', '[A-Za-z0-9_-]{1,100}')
    ->middleware('device.auth')
    ->name('api.devices.events.store');

Route::post('/v1/devices/{identifier}/telemetry', [TelemetryController::class, 'store'])
    ->where('identifier', '[A-Za-z0-9_-]{1,100}')
    ->middleware('device.auth')
    ->name('api.devices.telemetry.store');
