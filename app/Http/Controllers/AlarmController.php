<?php

namespace App\Http\Controllers;

use App\Events\DeviceUpdated;
use App\Models\DeviceEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

// ALARM banner shown on every page (partials/alarm-banner) and its
// "Sudah ditangani" button.
class AlarmController extends Controller
{
    /** The banner, re-rendered for its live update. */
    public function banner(): JsonResponse
    {
        $html = view('partials.alarm-banner')->render();

        return response()->json(['html' => $html])->header('Cache-Control', 'no-store');
    }

    public function acknowledge(Request $request, DeviceEvent $event): JsonResponse|RedirectResponse
    {
        abort_unless($event->isAlarm(), 404);

        $event->acknowledge($request->user());
        // Other open pages drop it from their banner and show who handled it.
        if ($event->device) {
            DeviceUpdated::notify($event->device, 'alarm');
        }

        if ($request->expectsJson()) {
            return response()->json(['acknowledged' => true]);
        }

        return back();
    }
}
