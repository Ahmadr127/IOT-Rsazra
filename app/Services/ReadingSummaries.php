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

        $rows = DB::affectingStatement(<<<'SQL'
            INSERT INTO device_reading_hourly
                (device_id, hour, temp_in_min, temp_in_avg, temp_in_max,
                 temp_out_min, temp_out_avg, temp_out_max, delta_avg, samples, alarm_samples)
            SELECT device_id, date_trunc('hour', recorded_at),
                   MIN(temperature_in), ROUND(AVG(temperature_in), 2), MAX(temperature_in),
                   MIN(temperature_out), ROUND(AVG(temperature_out), 2), MAX(temperature_out),
                   ROUND(AVG(delta), 2), COUNT(*), COUNT(*) FILTER (WHERE state = 'ALARM')
            FROM device_readings
            WHERE recorded_at >= ? AND recorded_at < ?
            GROUP BY device_id, date_trunc('hour', recorded_at)
            ON CONFLICT (device_id, hour) DO UPDATE SET
                temp_in_min = EXCLUDED.temp_in_min, temp_in_avg = EXCLUDED.temp_in_avg, temp_in_max = EXCLUDED.temp_in_max,
                temp_out_min = EXCLUDED.temp_out_min, temp_out_avg = EXCLUDED.temp_out_avg, temp_out_max = EXCLUDED.temp_out_max,
                delta_avg = EXCLUDED.delta_avg, samples = EXCLUDED.samples, alarm_samples = EXCLUDED.alarm_samples
            SQL, [$from, $until]);

        DeviceReading::query()->where('recorded_at', '<', now()->subDays(DeviceReading::RETENTION_DAYS))->delete();
        DB::table('device_reading_hourly')->where('hour', '<', now()->subDays(self::HOURLY_RETENTION_DAYS))->delete();

        return $rows;
    }
}
