<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Boards are adopted from the website instead of being registered by hand,
// and each device has a list of sensor channels (DS18B20 temperature or an
// analog pressure transducer) that the website pushes to it as config.
//
// Existing devices keep working: they count as adopted, get the profile
// "ac_temperature" and two channels "in" (INLET) and "out" (OUTLET). The
// DS18B20 addresses that were built into firmware 1.x are filled in for
// AC-SERVER-01. Existing readings and hourly history are copied into the
// per-channel form, so no history is lost.
return new class extends Migration
{
    // ROM addresses that firmware 1.x had built in (AC-SERVER-01).
    private const LEGACY_ROMS = ['in' => '28B641DC0000009C', 'out' => '282980D8000000E8'];

    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('mac_address', 17)->nullable()->unique();
            $table->string('profile', 32)->default('ac_temperature');
            $table->timestampTz('adopted_at')->nullable();
            // Set by "Lepas perangkat" until the board shows up in the lobby again.
            $table->boolean('release_pending')->default(false);
            // Claim ID of the board while its retained adoption reply is still on the broker.
            $table->string('adoption_claim', 32)->nullable();
            $table->unsignedInteger('config_version')->default(0);
            $table->unsignedInteger('applied_config_version')->nullable();
            $table->unsignedInteger('reading_interval_ms')->default(2000);
            $table->unsignedSmallInteger('onewire_pin')->default(4);
            $table->string('firmware_version', 20)->nullable();
            $table->jsonb('hardware')->nullable();
            $table->timestampTz('hardware_at')->nullable();
        });

        Schema::create('device_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('key', 12);
            $table->string('label', 60);
            $table->string('type', 16);          // ds18b20 | analog
            $table->string('role', 16)->nullable();  // inlet | outlet (ac_temperature)
            $table->jsonb('settings');           // rom / pin, divider, v_min, v_max, min, max
            $table->string('unit', 12);
            $table->decimal('rule_min', 10, 3)->nullable();
            $table->decimal('rule_max', 10, 3)->nullable();
            $table->decimal('live_value', 10, 3)->nullable();
            $table->timestampTz('live_at')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['device_id', 'key']);
        });

        Schema::create('pending_devices', function (Blueprint $table) {
            $table->id();
            $table->string('claim', 32)->unique();
            $table->string('mac_address', 17);
            $table->string('code', 4);
            $table->string('firmware_version', 20)->nullable();
            $table->jsonb('hardware')->nullable();
            $table->boolean('ignored')->default(false);
            $table->timestampTz('first_seen_at');
            $table->timestampTz('last_seen_at');
            $table->index('mac_address');
        });

        Schema::table('device_readings', function (Blueprint $table) {
            $table->jsonb('values')->nullable();
        });
        Schema::table('device_events', function (Blueprint $table) {
            $table->jsonb('values')->nullable();
        });

        Schema::create('device_channel_hourly', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('channel_key', 12);
            $table->timestampTz('hour');
            $table->decimal('value_min', 10, 3)->nullable();
            $table->decimal('value_avg', 10, 3)->nullable();
            $table->decimal('value_max', 10, 3)->nullable();
            $table->unsignedInteger('samples');
            $table->unique(['device_id', 'channel_key', 'hour']);
        });

        $now = now();
        foreach (DB::table('devices')->get(['id', 'identifier', 'created_at']) as $device) {
            $legacy = $device->identifier === 'AC-SERVER-01';
            foreach (['in' => ['INLET', 'inlet', 0], 'out' => ['OUTLET', 'outlet', 1]] as $key => [$label, $role, $position]) {
                DB::table('device_channels')->insert([
                    'device_id' => $device->id, 'key' => $key, 'label' => $label, 'type' => 'ds18b20', 'role' => $role,
                    'settings' => json_encode(['rom' => $legacy ? self::LEGACY_ROMS[$key] : null]),
                    'unit' => '°C', 'position' => $position, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('devices')->where('id', $device->id)->update([
                'adopted_at' => $device->created_at ?? $now,
                'config_version' => 1,
            ]);
        }

        DB::statement(<<<'SQL'
            UPDATE device_readings
            SET "values" = jsonb_strip_nulls(jsonb_build_object('in', temperature_in, 'out', temperature_out))
            SQL);
        DB::statement(<<<'SQL'
            UPDATE device_events
            SET "values" = jsonb_strip_nulls(jsonb_build_object('in', temperature_in, 'out', temperature_out))
            WHERE temperature_in IS NOT NULL OR temperature_out IS NOT NULL
            SQL);
        DB::statement(<<<'SQL'
            INSERT INTO device_channel_hourly (device_id, channel_key, hour, value_min, value_avg, value_max, samples)
            SELECT device_id, 'in', hour, temp_in_min, temp_in_avg, temp_in_max, samples
            FROM device_reading_hourly WHERE temp_in_avg IS NOT NULL
            UNION ALL
            SELECT device_id, 'out', hour, temp_out_min, temp_out_avg, temp_out_max, samples
            FROM device_reading_hourly WHERE temp_out_avg IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('device_channel_hourly');
        Schema::table('device_events', fn (Blueprint $table) => $table->dropColumn('values'));
        Schema::table('device_readings', fn (Blueprint $table) => $table->dropColumn('values'));
        Schema::dropIfExists('pending_devices');
        Schema::dropIfExists('device_channels');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropUnique(['mac_address']);
            $table->dropColumn([
                'mac_address', 'profile', 'adopted_at', 'release_pending', 'adoption_claim', 'config_version',
                'applied_config_version', 'reading_interval_ms', 'onewire_pin', 'firmware_version', 'hardware', 'hardware_at',
            ]);
        });
    }
};
