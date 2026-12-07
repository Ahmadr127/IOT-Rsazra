<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Sensor types are managed on the website ("Jenis sensor"). Each type uses a
// driver the firmware already has (ds18b20, analog, digital) and holds the
// values a new sensor of that type starts with.
//
// The two fixed choices so far become the first two types, and existing
// channels point at them. The profile "pressure" becomes "sensors" (a list of
// sensors of any type).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sensor_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('driver', 16);          // ds18b20 | analog | digital
            $table->string('unit', 12)->nullable();
            $table->unsignedTinyInteger('decimals')->default(2);
            $table->jsonb('settings');             // driver defaults, see SensorType
            $table->decimal('rule_min', 10, 3)->nullable();
            $table->decimal('rule_max', 10, 3)->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });

        Schema::table('device_channels', function (Blueprint $table) {
            $table->foreignId('sensor_type_id')->nullable()->after('device_id')->constrained()->restrictOnDelete();
        });

        $now = now();
        $ds18b20 = DB::table('sensor_types')->insertGetId([
            'name' => 'Suhu DS18B20', 'driver' => 'ds18b20', 'unit' => '°C', 'decimals' => 2,
            'settings' => json_encode((object) []),
            'description' => 'Probe suhu digital one-wire. Beberapa probe bisa berbagi satu pin data.',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $analog = DB::table('sensor_types')->insertGetId([
            'name' => 'Tekanan analog (0.5–4.5 V)', 'driver' => 'analog', 'unit' => 'bar', 'decimals' => 2,
            'settings' => json_encode(['min' => 0, 'max' => 10, 'v_min' => 0.5, 'v_max' => 4.5, 'divider' => 1.5]),
            'description' => 'Transduser tekanan dengan keluaran 0.5–4.5 V, lewat pembagi tegangan 10 kΩ / 20 kΩ.',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        DB::table('device_channels')->where('type', 'ds18b20')->update(['sensor_type_id' => $ds18b20]);
        DB::table('device_channels')->where('type', 'analog')->update(['sensor_type_id' => $analog]);
        DB::table('devices')->where('profile', 'pressure')->update(['profile' => 'sensors', 'device_type' => 'sensors']);
    }

    public function down(): void
    {
        DB::table('devices')->where('profile', 'sensors')->update(['profile' => 'pressure', 'device_type' => 'pressure']);
        Schema::table('device_channels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sensor_type_id');
        });
        Schema::dropIfExists('sensor_types');
    }
};
