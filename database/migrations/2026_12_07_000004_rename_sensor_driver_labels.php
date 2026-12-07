<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Drivers are now shown by protocol (One-Wire, Analog, Digital) instead of by
// chip, so the seeded temperature type is called plain "Suhu". Only the name
// changes; driver keys and the firmware config stay the same.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('sensor_types')->where('name', 'Suhu')->doesntExist()) {
            DB::table('sensor_types')->where('name', 'Suhu DS18B20')->update(['name' => 'Suhu', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (DB::table('sensor_types')->where('name', 'Suhu DS18B20')->doesntExist()) {
            DB::table('sensor_types')->where('name', 'Suhu')->where('driver', 'ds18b20')->update(['name' => 'Suhu DS18B20', 'updated_at' => now()]);
        }
    }
};
