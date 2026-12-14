<?php

namespace App\Support;

use App\Models\Device;
use App\Models\DeviceChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The per-sensor widgets on the Dashboard and the device page, drawn by the
 * sensor type's "Tampilan" (see SensorType::DISPLAYS).
 *
 * Gauge zones: red outside the ALARM limits, yellow in the last 10% of the
 * gauge range before a limit (WARNING_SHARE), green in between.
 *
 * history() gathers the last 24 hours from the raw readings (kept 3 days):
 * min / average / max per sensor, the on/off timeline of lamps and the
 * points of small charts. Two queries for all devices together, the second
 * only when a lamp or chart is shown.
 */
class SensorWidget
{
    /** Status colours, the same as the status badges. */
    public const COLORS = [
        'NORMAL' => '#047857',
        'ALARM' => '#DC2626',
        'SENSOR_FAULT' => '#D97706',
        'OFFLINE' => '#A1A1AA',
    ];

    public const ZONE_COLORS = ['green' => '#047857', 'yellow' => '#EAB308', 'red' => '#DC2626'];

    /** Share of the gauge range before an ALARM limit that is yellow. */
    public const WARNING_SHARE = 0.1;

    /**
     * Bucket of the small chart's points: the history's span split in about
     * SPARK_POINTS buckets, between one minute (a new board with minutes of
     * readings still gets a line) and 10 minutes (a full day).
     */
    private const SPARK_BUCKET_MIN_MS = 60000;

    private const SPARK_BUCKET_MAX_MS = 600000;

    private const SPARK_POINTS = 144;

    private const DAY_MS = 86400000;

    /**
     * Coloured bands of a gauge, low to high. $range is the gauge's scale:
     * the sensor's gaugeRange() unless the card has a fixed scale.
     *
     * @return list<array{from: float, to: float, color: string}>
     */
    public static function zones(DeviceChannel $channel, ?array $range = null): array
    {
        [$a, $b] = $range ?? $channel->gaugeRange();
        $warn = ($b - $a) * self::WARNING_SHARE;
        [$lo, $hi] = $channel->alarmLimits();
        $c = self::ZONE_COLORS;

        $bands = [];
        $greenFrom = $a;
        $greenTo = $b;
        if ($lo !== null) {
            $bands[] = [$a, $lo, $c['red']];
            $bands[] = [$lo, min($lo + $warn, $hi ?? $b), $c['yellow']];
            $greenFrom = $lo + $warn;
        }
        if ($hi !== null) {
            $bands[] = [max($hi - $warn, $lo ?? $a), $hi, $c['yellow']];
            $bands[] = [$hi, $b, $c['red']];
            $greenTo = $hi - $warn;
        }
        if ($greenFrom < $greenTo) {
            $bands[] = [$greenFrom, $greenTo, $c['green']];
        }

        $zones = [];
        foreach ($bands as [$from, $to, $color]) {
            $from = max($a, min($b, $from));
            $to = max($a, min($b, $to));
            if ($to > $from) {
                $zones[] = ['from' => $from, 'to' => $to, 'color' => $color];
            }
        }
        usort($zones, fn ($x, $y) => $x['from'] <=> $y['from']);

        return $zones;
    }

    /** Position of a value on the scale, 0..1 (clamped). */
    public static function fraction(?float $value, array $range): float
    {
        [$a, $b] = $range;
        if ($value === null || $b <= $a) {
            return 0.0;
        }

        return max(0.0, min(1.0, ($value - $a) / ($b - $a)));
    }

    /** SVG path of the gauge arc between two positions (0 = left end, 1 = right end). */
    public static function arc(float $from, float $to): string
    {
        $point = function (float $f) {
            $angle = M_PI * (1 - $f);

            return sprintf('%.2f %.2f', 100 + 80 * cos($angle), 100 - 80 * sin($angle));
        };

        return "M {$point($from)} A 80 80 0 0 1 {$point($to)}";
    }

    /**
     * @param  Collection<int, Device>  $devices  with channels loaded
     * @return array<int, array{stats: array<string, array{min: float, avg: float, max: float}>, timeline: array<string, array<string, mixed>>, spark: array<string, list<array{0: int, 1: float}>>}>
     */
    public static function history(Collection $devices): array
    {
        $devices = $devices->filter(fn (Device $d) => $d->channels->isNotEmpty())->keyBy('id');
        $out = $devices->map(fn () => ['stats' => [], 'timeline' => [], 'spark' => []])->all();
        if ($devices->isEmpty()) {
            return $out;
        }
        $now = now();
        $since = $now->copy()->subDay();

        // Min / average / max of every numeric value, all devices in one query.
        $ids = $devices->keys()->all();
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::select(
            'select r.device_id, kv.key, min((kv.value #>> \'{}\')::float8) as vmin, avg((kv.value #>> \'{}\')::float8) as vavg, max((kv.value #>> \'{}\')::float8) as vmax
               from device_readings r cross join lateral jsonb_each(r."values") kv
              where r.device_id in ('.$marks.') and r.recorded_at >= ? and jsonb_typeof(kv.value) = \'number\'
              group by r.device_id, kv.key',
            [...$ids, $since]
        );
        foreach ($rows as $row) {
            $out[$row->device_id]['stats'][$row->key] = ['min' => (float) $row->vmin, 'avg' => (float) $row->vavg, 'max' => (float) $row->vmax];
        }

        // Lamps and charts need the readings themselves.
        $wanted = $devices->map(fn (Device $d) => $d->channels->filter(fn (DeviceChannel $c) => in_array($c->display(), ['lamp', 'chart'], true)))
            ->filter->isNotEmpty();
        if ($wanted->isEmpty()) {
            return $out;
        }
        $readings = DB::table('device_readings')
            ->whereIn('device_id', $wanted->keys()->all())
            ->where('recorded_at', '>=', $since)
            ->orderBy('recorded_at')
            ->get(['device_id', 'recorded_at', 'values'])
            ->groupBy('device_id');

        foreach ($wanted as $deviceId => $channels) {
            $device = $devices[$deviceId];
            $points = ($readings[$deviceId] ?? collect())->map(fn ($r) => [
                Carbon::parse($r->recorded_at)->getTimestampMs(),
                json_decode((string) $r->values, true) ?: [],
            ])->all();
            foreach ($channels as $channel) {
                $series = [];
                foreach ($points as [$ms, $values]) {
                    $v = $values[$channel->key] ?? null;
                    if (is_numeric($v)) {
                        $series[] = [$ms, (float) $v];
                    }
                }
                // The newest live value ends the series (history is thinned).
                $liveMs = $channel->live_at?->getTimestampMs();
                if ($channel->live_value !== null && $liveMs !== null && $liveMs >= $since->getTimestampMs()
                    && ($series === [] || $liveMs > end($series)[0])) {
                    $series[] = [$liveMs, (float) $channel->live_value];
                }

                if ($channel->display() === 'lamp') {
                    $out[$deviceId]['timeline'][$channel->key] = self::timeline($series, $since->getTimestampMs(),
                        $device->isOnline() ? $now->getTimestampMs() : null);
                } else {
                    $out[$deviceId]['spark'][$channel->key] = self::spark($series);
                }
            }
        }

        return $out;
    }

    /**
     * On/off segments over the last 24 hours, as shares of the bar, and the
     * most recent changes. The last state lasts until now while the device
     * is online, else until the last reading.
     *
     * @param  list<array{0: int, 1: float}>  $series
     * @return array{segments: list<array{left: float, width: float, on: bool}>, changes: list<array{at: Carbon, on: bool}>, count: int}
     */
    private static function timeline(array $series, int $startMs, ?int $nowMs): array
    {
        $segments = [];
        $changes = [];
        $current = null;
        $last = $startMs;
        foreach ($series as [$ms, $v]) {
            $on = $v >= 0.5;
            if ($current === null || $on !== $current['on']) {
                if ($current !== null) {
                    $segments[] = [$current['from'], $ms, $current['on']];
                    $changes[] = ['at' => Carbon::createFromTimestampMs($ms), 'on' => $on];
                }
                $current = ['from' => $ms, 'on' => $on];
            }
            $last = $ms;
        }
        if ($current !== null) {
            $segments[] = [$current['from'], max($last, $nowMs ?? 0), $current['on']];
        }

        $share = fn (int $ms) => max(0, min(100, ($ms - $startMs) / self::DAY_MS * 100));

        return [
            'segments' => array_map(fn ($s) => ['left' => $share($s[0]), 'width' => max(0.3, $share($s[1]) - $share($s[0])), 'on' => $s[2]], $segments),
            'changes' => array_slice(array_reverse($changes), 0, 5),
            'count' => count($changes),
        ];
    }

    /**
     * Points of the small chart: averages of 1 to 10 minutes (by the span of
     * the history), never empty points.
     *
     * @param  list<array{0: int, 1: float}>  $series
     * @return list<array{0: int, 1: float}>
     */
    public static function spark(array $series): array
    {
        if ($series === []) {
            return [];
        }
        $span = end($series)[0] - $series[0][0];
        $size = max(self::SPARK_BUCKET_MIN_MS, min(self::SPARK_BUCKET_MAX_MS, intdiv($span, self::SPARK_POINTS)));

        // Each point sits at the time of the newest reading in its bucket.
        $buckets = [];
        foreach ($series as [$ms, $v]) {
            $b = intdiv($ms, $size);
            $buckets[$b]['at'] = $ms;
            $buckets[$b]['values'][] = $v;
        }

        return array_values(array_map(
            fn ($b) => [$b['at'], round(array_sum($b['values']) / count($b['values']), 3)],
            $buckets,
        ));
    }
}
