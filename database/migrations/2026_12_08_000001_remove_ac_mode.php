<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// There is only one kind of device now: 1–8 sensors of any type, each with
// its own alarm limits. Temperature is an ordinary sensor type and the
// inlet / outlet / ΔT rule is gone.
//
// Former "Mode AC" devices keep their channels "in" and "out" (so their
// history and the board's config stay the same); the old inlet limit becomes
// the maximum of the "in" sensor. Readings and events already carry every
// value in "values", so the inlet/outlet/ΔT columns are dropped.
return new class extends Migration
{
    public function up(): void
    {
        $typeId = DB::table('sensor_types')->where('driver', 'ds18b20')->orderBy('id')->value('id');
        $now = now();

        foreach (DB::table('devices')->where('profile', 'ac_temperature')->get(['id', 'rule_temp_high']) as $device) {
            DB::table('device_channels')->where('device_id', $device->id)->where('role', 'inlet')
                ->update(['rule_max' => $device->rule_temp_high, 'updated_at' => $now]);
            DB::table('device_channels')->where('device_id', $device->id)->whereNull('sensor_type_id')
                ->update(['sensor_type_id' => $typeId, 'updated_at' => $now]);
            DB::table('devices')->where('id', $device->id)->update(['device_type' => 'sensors', 'updated_at' => $now]);
        }

        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['profile', 'rule_temp_high', 'rule_delta_min', 'live_temperature_in', 'live_temperature_out', 'live_delta']);
        });
        Schema::table('device_channels', fn (Blueprint $table) => $table->dropColumn('role'));
        Schema::table('device_readings', fn (Blueprint $table) => $table->dropColumn(['temperature_in', 'temperature_out', 'delta']));
        Schema::table('device_events', fn (Blueprint $table) => $table->dropColumn(['temperature_in', 'temperature_out', 'delta']));
    }

    // Puts the columns back (empty); devices come back as "Sensor umum".
    // Restore the backup to get the old values.
    public function down(): void
    {
        foreach (['device_readings', 'device_events'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->decimal('temperature_in', 5, 2)->nullable();
                $table->decimal('temperature_out', 5, 2)->nullable();
                $table->decimal('delta', 5, 2)->nullable();
            });
        }
        Schema::table('device_channels', fn (Blueprint $table) => $table->string('role', 16)->nullable());
        Schema::table('devices', function (Blueprint $table) {
            $table->string('profile', 32)->default('sensors');
            $table->decimal('rule_temp_high', 5, 2)->default(30);
            $table->decimal('rule_delta_min', 5, 2)->default(3);
            $table->decimal('live_temperature_in', 5, 2)->nullable();
            $table->decimal('live_temperature_out', 5, 2)->nullable();
            $table->decimal('live_delta', 5, 2)->nullable();
        });
    }
};
