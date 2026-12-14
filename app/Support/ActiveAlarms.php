<?php

namespace App\Support;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Models\DeviceEvent;
use Illuminate\Support\Collection;

/**
 * ALARMs going on right now, for the banner on every page: devices that are
 * online with a confirmed ALARM (the same rule as "Alarm aktif" on the
 * Dashboard). Each one is tied to the ALARM event that started it, which is
 * what "Sudah ditangani" acknowledges.
 */
class ActiveAlarms
{
    /**
     * @return Collection<int, array{device: Device, event: ?DeviceEvent, sensors: list<string>}>
     */
    public static function all(): Collection
    {
        return Device::query()
            ->where('is_enabled', true)
            ->where('live_state', 'ALARM')
            ->with(['channels'])
            ->orderBy('name')
            ->get()
            ->filter->isOnline()
            ->map(function (Device $device) {
                $event = $device->events()
                    ->where('event_type', 'ALARM')
                    ->latest('received_at')
                    ->latest('id')
                    ->first();

                $sensors = $device->channels
                    ->filter(fn (DeviceChannel $c) => $c->status(true) === 'ALARM')
                    ->map(fn (DeviceChannel $c) => trim($c->label.' '.$c->formatValue($c->live_value).' '.$c->displayUnit()))
                    ->values()
                    ->all();

                return ['device' => $device, 'event' => $event, 'sensors' => $sensors];
            })
            ->values();
    }

    /** Not acknowledged yet: these show in the banner, count in the tab title and beep. */
    public static function unacknowledged(): Collection
    {
        return self::all()->reject(fn (array $a) => $a['event']?->isAcknowledged() ?? false)->values();
    }
}
