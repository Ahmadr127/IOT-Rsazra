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
 * points of small charts. One query for all devices together (stats and
 * chart buckets computed by the database), a second only when a lamp is shown.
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

        // One pass over the readings, in the database, for all devices:
        // min / average / max of every numeric value ('s' rows), and the small
        // charts' points already averaged per bucket ('p' rows, see spark()).
        // Doing this in PHP took most of a second with tens of devices.
        // Sensors drawn as a small chart, with the time of their live value
        // (it ends the chart, so it counts in the chart's span).
        $sinceMs = $since->getTimestampMs();
        $charts = [];
        foreach ($devices as $d) {
            foreach ($d->channels as $c) {
                if ($c->display() === 'chart') {
                    $liveMs = $c->live_at?->getTimestampMs();
                    array_push($charts, $d->id, $c->key, $c->live_value !== null && $liveMs >= $sinceMs ? $liveMs : null);
                }
            }
        }
        $ids = $devices->keys()->all();
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $chartRows = $charts === []
            ? 'select null::bigint, null::text, null::bigint where false'
            : 'values '.implode(',', array_fill(0, count($charts) / 3, '(?::bigint, ?::text, ?::bigint)'));
        $rows = DB::select(<<<SQL
            with pts as (
                select r.device_id, kv.key, (extract(epoch from r.recorded_at) * 1000)::bigint as ms, (kv.value #>> '{}')::float8 as v
                  from device_readings r cross join lateral jsonb_each(r."values") kv
                 where r.device_id in ({$marks}) and r.recorded_at >= ? and jsonb_typeof(kv.value) = 'number'
            ), stats as (
                select device_id, key, min(v) as vmin, avg(v) as vavg, max(v) as vmax, min(ms) as first_ms, max(ms) as last_ms
                  from pts group by device_id, key
            ), charts (device_id, key, live_ms) as (
                {$chartRows}
            ), size as (
                select s.device_id, s.key,
                       greatest(?::bigint, least(?::bigint, (greatest(s.last_ms, c.live_ms) - s.first_ms) / ?)) as size
                  from stats s join charts c using (device_id, key)
            )
            select 's' as kind, device_id, key, null::bigint as at, vmin, vavg, vmax, null::bigint as n, null::bigint as size
              from stats
            union all
            select 'p', p.device_id, p.key, max(p.ms), null, sum(p.v), null, count(*), min(z.size)
              from pts p join size z using (device_id, key)
             group by p.device_id, p.key, p.ms / z.size
            order by 4
            SQL,
            [...$ids, $since, ...$charts, self::SPARK_BUCKET_MIN_MS, self::SPARK_BUCKET_MAX_MS, self::SPARK_POINTS]
        );
        $buckets = [];
        foreach ($rows as $row) {
            if ($row->kind === 's') {
                $out[$row->device_id]['stats'][$row->key] = ['min' => (float) $row->vmin, 'avg' => (float) $row->vavg, 'max' => (float) $row->vmax];
            } else {
                $buckets[$row->device_id][$row->key][] = [(int) $row->at, (float) $row->vavg, (int) $row->n, (int) $row->size];
            }
        }

        foreach ($devices as $deviceId => $device) {
            foreach ($device->channels as $channel) {
                if ($channel->display() !== 'chart') {
                    continue;
                }
                $points = $buckets[$deviceId][$channel->key] ?? [];
                // The newest live value ends the chart (history is thinned):
                // part of the last bucket, or a point of its own.
                $liveMs = $channel->live_at?->getTimestampMs();
                if ($channel->live_value !== null && $liveMs !== null && $liveMs >= $since->getTimestampMs()
                    && ($points === [] || $liveMs > end($points)[0])) {
                    $live = (float) $channel->live_value;
                    $last = array_key_last($points);
                    // Same bucket size as the database used (live value included in the span).
                    if ($last !== null && intdiv($points[$last][0], $points[$last][3]) === intdiv($liveMs, $points[$last][3])) {
                        $points[$last] = [$liveMs, $points[$last][1] + $live, $points[$last][2] + 1, $points[$last][3]];
                    } else {
                        $points[] = [$liveMs, $live, 1, 0];
                    }
                }
                $out[$deviceId]['spark'][$channel->key] = array_map(fn ($p) => [$p[0], round($p[1] / $p[2], 3)], $points);
            }
        }

        // Lamps need every reading, for their on/off changes.
        $wanted = $devices->map(fn (Device $d) => $d->channels->filter(fn (DeviceChannel $c) => $c->display() === 'lamp'))
            ->filter->isNotEmpty();
        if ($wanted->isEmpty()) {
            return $out;
        }
        $readings = DB::table('device_readings')
            ->whereIn('device_id', $wanted->keys()->all())
            ->where('recorded_at', '>=', $since)
            ->orderBy('recorded_at')
            ->selectRaw('device_id, (extract(epoch from recorded_at) * 1000)::bigint as ms, "values"')
            ->get()
            ->groupBy('device_id');

        foreach ($wanted as $deviceId => $channels) {
            $device = $devices[$deviceId];
            $points = ($readings[$deviceId] ?? collect())->map(fn ($r) => [
                (int) $r->ms,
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
                $liveMs = $channel->live_at?->getTimestampMs();
                if ($channel->live_value !== null && $liveMs !== null && $liveMs >= $since->getTimestampMs()
                    && ($series === [] || $liveMs > end($series)[0])) {
                    $series[] = [$liveMs, (float) $channel->live_value];
                }
                $out[$deviceId]['timeline'][$channel->key] = self::timeline($series, $since->getTimestampMs(),
                    $device->isOnline() ? $now->getTimestampMs() : null);
            }
        }

        return $out;
    }

    /** Bucket of the small chart for a history spanning $spanMs (see SPARK_POINTS). */
    private static function sparkBucketSize(int $spanMs): int
    {
        return max(self::SPARK_BUCKET_MIN_MS, min(self::SPARK_BUCKET_MAX_MS, intdiv($spanMs, self::SPARK_POINTS)));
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
        $size = self::sparkBucketSize(end($series)[0] - $series[0][0]);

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
