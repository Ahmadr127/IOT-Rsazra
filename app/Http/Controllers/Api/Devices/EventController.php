<?php

namespace App\Http\Controllers\Api\Devices;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\DeviceIngest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventController extends Controller
{
    public function store(Request $request, DeviceIngest $ingest): JsonResponse
    {
        $data = $request->validate(DeviceIngest::eventRules());

        /** @var Device $device */
        $device = $request->attributes->get('authenticated_device');
        $event = $ingest->recordEvent($device, $data);

        return response()->json([
            'data' => [
                'id' => $event->id,
                'device_id' => $device->identifier,
                'event_type' => $event->event_type,
                'received_at' => $event->received_at->toIso8601String(),
            ],
        ], 201);
    }
}
