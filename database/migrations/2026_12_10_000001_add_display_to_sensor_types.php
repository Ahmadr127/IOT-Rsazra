<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// "Tampilan": how a sensor of this type is drawn on the Dashboard and the
// device page (gauge | number | lamp | chart, see SensorType::DISPLAYS).
// range_min / range_max are the ends of the gauge scale (NULL = automatic).
// Existing types get the default of their driver: On/off (digital) a status
// lamp, everything else a gauge.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sensor_types', function (Blueprint $table) {
            $table->string('display', 16)->default('gauge');
            $table->decimal('range_min', 10, 3)->nullable();
            $table->decimal('range_max', 10, 3)->nullable();
        });

        DB::table('sensor_types')->where('driver', 'digital')->update(['display' => 'lamp']);
        DB::table('sensor_types')->where('driver', '!=', 'digital')->update(['display' => 'gauge']);
    }

    public function down(): void
    {
        Schema::table('sensor_types', function (Blueprint $table) {
            $table->dropColumn(['display', 'range_min', 'range_max']);
        });
    }
};
