<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceEvent;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DashboardController extends Controller
{
    private const CHART_MINUTES = 30;

    private const CHART_MAX_POINTS = 600;

    public function __invoke(): View
    {
        $allDevices = Device::query()->with('latestEvent')->orderBy('name')->get();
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
            ->where('event_type', '!=', 'HEARTBEAT')
            ->with('device:id,identifier')
            ->latest('received_at')
            ->limit(20)
            ->get();

        $chartDevice = $devices->first();
        $points = collect();
        if ($chartDevice) {
            $since = now()->subMinutes(self::CHART_MINUTES);
            $points = $chartDevice->readings()
                ->where('recorded_at', '>=', $since)
                ->latest('recorded_at')
                ->limit(self::CHART_MAX_POINTS)
                ->get(['temperature_in', 'temperature_out', 'recorded_at as at']);
            if ($points->isEmpty()) {
                $points = $chartDevice->events()
                    ->where('received_at', '>=', $since)
                    ->latest('received_at')
                    ->limit(self::CHART_MAX_POINTS)
                    ->get(['temperature_in', 'temperature_out', 'received_at as at']);
            }
            $points = $points->reverse()->values();

            // History is thinned; end the line at the newest live value.
            $live = $chartDevice->live_at;
            if ($live && $live->gte($since) && (! $points->last() || $live->gt(Carbon::parse($points->last()->at)))) {
                $points->push((object) [
                    'temperature_in' => $chartDevice->live_temperature_in,
                    'temperature_out' => $chartDevice->live_temperature_out,
                    'at' => $live,
                ]);
            }
        }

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
                'inlet' => $points->map(fn ($p) => $p->temperature_in === null ? null : (float) $p->temperature_in),
                'outlet' => $points->map(fn ($p) => $p->temperature_out === null ? null : (float) $p->temperature_out),
            ],
            'inletLimit' => $chartDevice ? $chartDevice->rules()['temp_high'] : (float) app(Settings::class)->get('temp_high'),
        ]);
    }
}
