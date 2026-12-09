<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceEvent;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DashboardController extends Controller
{
    private const CHART_MINUTES = 30;

    private const CHART_MAX_POINTS = 600;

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
        $charted = $chartDevice ? $chartDevice->channels->reject->isDigital()->values() : collect();
        $points = collect();
        if ($chartDevice) {
            $since = now()->subMinutes(self::CHART_MINUTES);
            $points = $chartDevice->readings()
                ->where('recorded_at', '>=', $since)
                ->latest('recorded_at')
                ->limit(self::CHART_MAX_POINTS)
                ->get(['values', 'recorded_at as at']);
            if ($points->isEmpty()) {
                $points = $chartDevice->events()
                    ->where('received_at', '>=', $since)
                    ->latest('received_at')
                    ->limit(self::CHART_MAX_POINTS)
                    ->get(['values', 'received_at as at']);
            }
            $points = $points->reverse()->values();

            // History is thinned; end the line at the newest live value.
            $live = $chartDevice->live_at;
            if ($live && $live->gte($since) && (! $points->last() || $live->gt(Carbon::parse($points->last()->at)))) {
                $points->push((object) [
                    'values' => $charted->mapWithKeys(fn ($c) => [$c->key => $c->live_value])->all(),
                    'at' => $live,
                ]);
            }
        }
        $units = $charted->pluck('unit')->unique();

        return view('dashboard', [
            'telemetryDevices' => $devices,
            'allDevices' => $allDevices,
            'conditions' => $conditions,
            'summary' => $summary,
            'recentEvents' => $recentEvents,
            'chartDevice' => $chartDevice,
            'chartMinutes' => self::CHART_MINUTES,
            'chart' => [
                'labels' => $points->map(fn ($p) => Carbon::parse($p->at)->inDisplayTz()->format('H:i:s')),
                'unit' => $units->count() === 1 ? $units->first() : '',
                // One line per sensor, and a dashed line at its upper alarm limit when it has one.
                'series' => $charted->map(fn ($c) => [
                    'key' => $c->key, 'label' => $c->label, 'max' => $c->rule_max === null ? null : (float) $c->rule_max,
                    'data' => $points->map(fn ($p) => isset($p->values[$c->key]) ? (float) $p->values[$c->key] : null),
                ])->all(),
                'device' => $chartDevice?->identifier,
                'maxPoints' => self::CHART_MAX_POINTS,
            ],
        ]);
    }
}
