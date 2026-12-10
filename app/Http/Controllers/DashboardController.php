<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceEvent;
use App\Support\SensorWidget;
use App\Support\TrendChart;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        $allDevices = Device::query()->with(['latestEvent', 'channels'])->orderBy('name')->get();
        $devices = $allDevices->filter(fn (Device $d) => $d->live_at !== null || $d->latestEvent !== null)->values();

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

        // The trend shows the first device with data that has a sensor with numbers.
        $chartDevice = $devices->first(fn (Device $d) => $d->channels->reject->isDigital()->isNotEmpty());
        $chart = $chartDevice ? TrendChart::for($chartDevice) : ['points' => 0, 'series' => [], 'device' => null];

        // Sensor widgets: devices with sensors, and their last 24 hours.
        $sensorDevices = $allDevices->filter(fn (Device $d) => $d->channels->isNotEmpty())->values();

        return view('dashboard', [
            'sensorDevices' => $sensorDevices,
            'sensorHistory' => SensorWidget::history($sensorDevices),
            'telemetryDevices' => $devices,
            'allDevices' => $allDevices,
            'conditions' => $conditions,
            'summary' => $summary,
            'recentEvents' => $recentEvents,
            'chartDevice' => $chartDevice,
            'chartMinutes' => $chart['minutes'] ?? Device::CHART_DEFAULTS['window'],
            'chart' => $chart,
        ]);
    }
}
