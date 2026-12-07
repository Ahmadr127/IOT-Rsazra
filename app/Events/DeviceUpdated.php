<?php

namespace App\Events;

use App\Models\Device;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

// Tells open dashboards that a device sent something new. Broadcast
// synchronously so no queue worker is needed.
class DeviceUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /** @param array<string, mixed> $live latest values, sent with "reading" updates */
    public function __construct(public string $identifier, public string $kind, public array $live = []) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('devices')];
    }

    public function broadcastAs(): string
    {
        return 'device.updated';
    }

    // The adoption lobby changed; only the page listing waiting boards reloads.
    public static function notifyLobby(string $kind = 'status'): void
    {
        try {
            broadcast(new self('', 'lobby', ['change' => $kind]));
        } catch (Throwable $e) {
            Log::warning('Live update broadcast failed: '.$e->getMessage());
        }
    }

    // A stopped Reverb server must never make the device API fail.
    public static function notify(Device $device, string $kind, array $live = []): void
    {
        try {
            broadcast(new self($device->identifier, $kind, $live));
        } catch (Throwable $e) {
            Log::warning('Live update broadcast failed: '.$e->getMessage());
        }
    }
}
