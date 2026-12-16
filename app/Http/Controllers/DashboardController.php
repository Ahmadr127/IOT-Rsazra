<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceEvent;
use App\Services\SimsIntegration;
use App\Support\SensorWidget;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /** Sort rank of a sensor card on the wall; anything else (unknown) ranks as OFFLINE. Mirrored in dashboard.blade.php. */
    public const STATUS_RANK = ['ALARM' => 0, 'SENSOR_FAULT' => 1, 'OFFLINE' => 2, 'NORMAL' => 3];

    public function __invoke(SimsIntegration $sims): View
    {
        $allDevices = Device::query()->with(['latestEvent', 'channels'])->orderBy('name')->get();

        $conditions = $allDevices->mapWithKeys(fn (Device $d) => [$d->id => $d->currentCondition()]);
        $summary = [
            'total' => $allDevices->count(),
            'online' => $allDevices->filter->isOnline()->count(),
            'alarm' => $allDevices->filter(fn ($d) => $d->isOnline() && ($conditions[$d->id]['state'] ?? null) === 'ALARM')->count(),
            'fault' => $allDevices->filter(fn ($d) => $d->isOnline() && ($conditions[$d->id]['state'] ?? null) === 'SENSOR_FAULT')->count(),
            'events24h' => DeviceEvent::query()->where('received_at', '>=', now()->subDay())->count(),
        ];
        $recentEvents = DeviceEvent::query()
            ->with('device:id,identifier,name')
            ->latest('received_at')
            ->limit(20)
            ->get();

        // Sensor widgets: devices with sensors, and their last 24 hours.
        $sensorDevices = $allDevices->filter(fn (Device $d) => $d->channels->isNotEmpty())->values();

        // The wall, most urgent first: ALARM, SENSOR_FAULT, OFFLINE, NORMAL.
        // Within a group the order stays by device name, then sensor order
        // (stable sort), so cards only move when their status changes.
        $sensorCards = $sensorDevices
            ->flatMap(function (Device $d) {
                $online = $d->isOnline();

                return $d->channels->map(fn ($ch) => [
                    'device' => $d, 'channel' => $ch, 'online' => $online, 'status' => $ch->status($online),
                ]);
            })
            ->values()
            ->map(fn (array $card, int $i) => $card + ['order' => $i])
            ->sortBy(fn (array $card) => [self::STATUS_RANK[$card['status']] ?? 2, $card['order']])
            ->values();

        // "Kirim ke SIMS" panel: only when the integration is on, and only devices sending to SIMS.
        $simsDevices = $sims->globallyEnabled()
            ? $allDevices->filter(fn (Device $d) => filled($d->sims_username) && $d->sims_enabled)->values()
            : collect();

        return view('dashboard', [
            'simsDevices' => $simsDevices,
            'sensorDevices' => $sensorDevices,
            'sensorCards' => $sensorCards,
            'sensorHistory' => SensorWidget::history($sensorDevices),
            'allDevices' => $allDevices,
            'conditions' => $conditions,
            'summary' => $summary,
            'recentEvents' => $recentEvents,
        ]);
    }
}
