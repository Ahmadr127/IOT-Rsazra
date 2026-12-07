<?php

namespace App\Services;

use App\Models\DeviceReading;
use Illuminate\Support\Facades\DB;

// Turns the raw readings (kept DeviceReading::RETENTION_DAYS) into hourly
// min/avg/max rows (kept HOURLY_RETENTION_DAYS), and removes what is too old.
// Safe to run any time: completed hours are recomputed, not duplicated.
class ReadingSummaries
{
    public const HOURLY_RETENTION_DAYS = 365;

    public function run(): int
    {
        $from = now()->subDays(DeviceReading::RETENTION_DAYS)->startOfHour();
        $until = now()->startOfHour();  // only completed hours

        // One row per channel per hour, from the values stored with each
        // kept reading. (device_reading_hourly is no longer written; its
        // history was copied into device_channel_hourly.)
        $rows = DB::affectingStatement(<<<'SQL'
            INSERT INTO device_channel_hourly (device_id, channel_key, hour, value_min, value_avg, value_max, samples)
            SELECT r.device_id, kv.key, date_trunc('hour', r.recorded_at),
                   MIN(x.v), ROUND(AVG(x.v), 3), MAX(x.v), COUNT(x.v)
            FROM device_readings r
            CROSS JOIN LATERAL jsonb_each(r."values") AS kv(key, value)
            CROSS JOIN LATERAL (SELECT CASE WHEN jsonb_typeof(kv.value) = 'number' THEN kv.value::text::numeric END AS v) x
            WHERE r."values" IS NOT NULL AND r.recorded_at >= ? AND r.recorded_at < ?
            GROUP BY r.device_id, kv.key, date_trunc('hour', r.recorded_at)
            HAVING COUNT(x.v) > 0
            ON CONFLICT (device_id, channel_key, hour) DO UPDATE SET
                value_min = EXCLUDED.value_min, value_avg = EXCLUDED.value_avg,
                value_max = EXCLUDED.value_max, samples = EXCLUDED.samples
            SQL, [$from, $until]);

        DeviceReading::query()->where('recorded_at', '<', now()->subDays(DeviceReading::RETENTION_DAYS))->delete();
        DB::table('device_channel_hourly')->where('hour', '<', now()->subDays(self::HOURLY_RETENTION_DAYS))->delete();

        return $rows;
    }
}
