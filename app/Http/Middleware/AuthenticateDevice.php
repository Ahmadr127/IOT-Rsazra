<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $device = Device::query()
            ->where('identifier', $request->route('identifier'))
            ->first();

        if (! $device) {
            return $this->error('device_not_found', 'Unknown device.', 404);
        }

        $token = $request->bearerToken();
        $storedHash = $device->api_token_hash;

        if (! is_string($token)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $token)
            || ! is_string($storedHash)
            || ! hash_equals($storedHash, hash('sha256', $token))) {
            return $this->error('invalid_device_token', 'Invalid device credentials.', 401);
        }

        if (! $device->is_enabled) {
            return $this->error('device_disabled', 'Device is disabled.', 403);
        }

        $request->attributes->set('authenticated_device', $device);

        return $next($request);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }
}
