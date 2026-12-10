<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceEvent;
use App\Support\SensorWidget;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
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

        return view('dashboard', [
            'sensorDevices' => $sensorDevices,
            'sensorHistory' => SensorWidget::history($sensorDevices),
            'allDevices' => $allDevices,
            'conditions' => $conditions,
            'summary' => $summary,
            'recentEvents' => $recentEvents,
        ]);
    }
}
