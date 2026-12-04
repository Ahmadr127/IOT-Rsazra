<?php

namespace App\Http\Controllers\Api\Devices;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\DeviceIngest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelemetryController extends Controller
{
    public function store(Request $request, DeviceIngest $ingest): JsonResponse
    {
        $data = $request->validate(DeviceIngest::readingRules());

        /** @var Device $device */
        $device = $request->attributes->get('authenticated_device');
        $ingest->recordReading($device, $data);

        return response()->json(['data' => ['received_at' => $device->live_at->toIso8601String()]], 201);
    }
}
