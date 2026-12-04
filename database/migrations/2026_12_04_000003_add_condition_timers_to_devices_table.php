<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The server now decides NORMAL / ALARM / SENSOR_FAULT from raw readings.
// These remember since when a condition has held, for the confirmation times.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->timestampTz('abnormal_since')->nullable();
            $table->timestampTz('normal_since')->nullable();
            $table->timestampTz('fault_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['abnormal_since', 'normal_since', 'fault_since']);
        });
    }
};
