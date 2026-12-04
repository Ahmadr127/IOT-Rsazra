<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One row per device per hour (min/avg/max), kept for a year. Raw readings
// are kept only a few days.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_reading_hourly', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('hour');
            $table->decimal('temp_in_min', 5, 2)->nullable();
            $table->decimal('temp_in_avg', 5, 2)->nullable();
            $table->decimal('temp_in_max', 5, 2)->nullable();
            $table->decimal('temp_out_min', 5, 2)->nullable();
            $table->decimal('temp_out_avg', 5, 2)->nullable();
            $table->decimal('temp_out_max', 5, 2)->nullable();
            $table->decimal('delta_avg', 5, 2)->nullable();
            $table->unsignedInteger('samples');
            $table->unsignedInteger('alarm_samples');
            $table->unique(['device_id', 'hour']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_reading_hourly');
    }
};
