<?php

namespace App\Support;

use App\Models\Device;
use Illuminate\Support\Carbon;

/**
 * Data for the "Tren" chart: the last N minutes of one device, as points
 * [epoch ms, value] on a real time axis. Used for the dashboard page and the
 * JSON the page fetches when the window changes.
 */
class TrendChart
{
    /** Longest window anybody can ask for, in minutes. */
    public const MAX_MINUTES = 60;

    private const MAX_POINTS = 600;

    /** @return array<string, mixed> */
    public static function for(Device $device, ?int $minutes = null): array
    {
        $device->loadMissing('channels');
        $settings = $device->chartSettings();
        $minutes = max(1, min(self::MAX_MINUTES, $minutes ?? $settings['window']));
        $charted = $device->chartedChannels();

        $since = now()->subMinutes($minutes);
        $points = $device->readings()
            ->where('recorded_at', '>=', $since)
            ->latest('recorded_at')
            ->limit(self::MAX_POINTS)
            ->get(['values', 'recorded_at as at']);
        if ($points->isEmpty()) {
            $points = $device->events()
                ->where('received_at', '>=', $since)
                ->latest('received_at')
                ->limit(self::MAX_POINTS)
                ->get(['values', 'received_at as at']);
        }
        $points = $points->reverse()->values();

        // History is thinned; end the line at the newest live value.
        $live = $device->live_at;
        if ($live && $live->gte($since) && (! $points->last() || $live->gt(Carbon::parse($points->last()->at)))) {
            $points->push((object) [
                'values' => $charted->mapWithKeys(fn ($c) => [$c->key => $c->live_value])->all(),
                'at' => $live,
            ]);
        }
        $units = $charted->pluck('unit')->unique();

        return [
            // Points are [epoch ms, value] on a real time axis: the line
            // spans silences instead of squeezing them away, and the page
            // keeps the window at the last $minutes by time.
            'points' => $points->count(),
            'unit' => $units->count() === 1 ? $units->first() : '',
            // One line per sensor, and a dashed line at its upper alarm limit when it has one.
            // Hidden sensors are sent too: the page leaves them out, so showing
            // one again needs no new request.
            'series' => $charted->map(fn ($c) => [
                'key' => $c->key, 'label' => $c->label, 'max' => $c->rule_max === null ? null : (float) $c->rule_max,
                // An unreadable value is left out, never sent as an empty point.
                'data' => $points
                    ->filter(fn ($p) => isset($p->values[$c->key]))
                    ->map(fn ($p) => [Carbon::parse($p->at)->getTimestamp() * 1000, (float) $p->values[$c->key]])
                    ->values(),
            ])->all(),
            'device' => $device->identifier,
            'url' => route('devices.trend', $device),
            'minutes' => $minutes,
            'windowMs' => $minutes * 60 * 1000,
            'settings' => $settings,
            // Server clock, so a viewer whose clock is off still sees the right window.
            'now' => now()->getTimestamp() * 1000,
        ];
    }
}
