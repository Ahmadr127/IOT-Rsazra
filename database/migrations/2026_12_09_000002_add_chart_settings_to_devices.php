<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Atur grafik": how this device's charts look (Tren window, Y axis, alarm
// limit lines, hidden sensors, line colours). NULL = the built-in defaults
// (Device::CHART_DEFAULTS), so existing devices look exactly as before.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->json('chart_settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('chart_settings');
        });
    }
};
