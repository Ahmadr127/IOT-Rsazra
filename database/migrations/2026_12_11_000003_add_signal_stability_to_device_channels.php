<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Per sensor: since when it reads without a gap, and when it last could not
// be read. An analog input with no sensor floats and drops in and out; the
// listener treats such a sensor as unreadable ("tidak stabil") and does not
// let it pass the registration probation (App\Services\DeviceIngest).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_channels', function (Blueprint $table) {
            $table->timestampTz('valid_since')->nullable();
            $table->timestampTz('invalid_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_channels', function (Blueprint $table) {
            $table->dropColumn(['valid_since', 'invalid_at']);
        });
    }
};
