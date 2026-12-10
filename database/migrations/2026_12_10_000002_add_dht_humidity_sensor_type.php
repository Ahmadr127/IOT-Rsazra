<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Driver "dht" (AM2301 / DHT21 / DHT22, firmware 2.4.0) and the sensor type
// "Kelembapan" its humidity channel starts with. The temperature channel of
// a DHT reuses the existing temperature type ("Suhu"). Nothing changes when
// a type called "Kelembapan" already exists.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('sensor_types')->whereRaw('lower(name) = ?', ['kelembapan'])->exists()) {
            return;
        }
        DB::table('sensor_types')->insert([
            'name' => 'Kelembapan',
            'driver' => 'dht',
            'unit' => '%RH',
            'decimals' => 1,
            'settings' => json_encode(['measure' => 'humidity']),
            'rule_min' => null,
            'rule_max' => 70,
            'description' => 'Kelembapan udara relatif dari sensor AM2301 / DHT21 / DHT22.',
            'display' => 'gauge',
            'range_min' => 0,
            'range_max' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('sensor_types')->where('name', 'Kelembapan')->where('driver', 'dht')->value('id');
        if ($id !== null && ! DB::table('device_channels')->where('sensor_type_id', $id)->exists()) {
            DB::table('sensor_types')->where('id', $id)->delete();
        }
    }
};
