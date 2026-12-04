<?php

namespace App\Http\Controllers\Api\Devices;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\DeviceIngest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HeartbeatController extends Controller
{
    public function store(Request $request, DeviceIngest $ingest): JsonResponse
    {
        if ($request->getContent() !== '') {
            return response()->json([
                'error' => [
                    'code' => 'heartbeat_payload_not_supported',
                    'message' => 'Heartbeat requests do not accept a payload.',
                ],
            ], 422);
        }

        /** @var Device $device */
        $device = $request->attributes->get('authenticated_device');
        $ingest->recordHeartbeat($device);

        return response()->json([
            'data' => [
                'device_id' => $device->identifier,
                'status' => 'online',
                'server_time' => $device->last_seen_at->toIso8601String(),
            ],
        ]);
    }
}
