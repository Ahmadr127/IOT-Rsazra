<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The gauge scale now follows the ALARM limits of each sensor
// (DeviceChannel::gaugeRange), so the hand-set "Rentang min/maks" of a
// sensor type is gone. down() brings the columns back empty (automatic).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sensor_types', function (Blueprint $table) {
            $table->dropColumn(['range_min', 'range_max']);
        });
    }

    public function down(): void
    {
        Schema::table('sensor_types', function (Blueprint $table) {
            $table->decimal('range_min', 10, 3)->nullable();
            $table->decimal('range_max', 10, 3)->nullable();
        });
    }
};
