<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Latest live reading per device, overwritten on every sample, so only a
// thinned sample has to be kept in device_readings.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('live_state', 20)->nullable();
            $table->decimal('live_temperature_in', 5, 2)->nullable();
            $table->decimal('live_temperature_out', 5, 2)->nullable();
            $table->decimal('live_delta', 5, 2)->nullable();
            $table->timestampTz('live_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['live_state', 'live_temperature_in', 'live_temperature_out', 'live_delta', 'live_at']);
        });
    }
};
