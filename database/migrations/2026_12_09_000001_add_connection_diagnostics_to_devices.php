<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Why a device went offline. The board reports its Wi-Fi signal and, after
// every (re)connect, why it last started and how long it has been running
// (firmware 2.3.0). The server compares that with the outage it saw.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->smallInteger('wifi_rssi')->nullable();         // dBm, last reported
            $table->string('wifi_ssid', 64)->nullable();           // network the board is on
            $table->string('boot_reason', 20)->nullable();         // power_on, brownout, panic, ...
            $table->timestamp('booted_at')->nullable();            // now - uptime when reported
            $table->timestamp('outage_started_at')->nullable();    // last outage: last time heard before it
            $table->timestamp('outage_ended_at')->nullable();      // last outage: back online
            $table->string('outage_cause', 20)->nullable();        // see Device::OUTAGE_CAUSES; pending until the board reports
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['wifi_rssi', 'wifi_ssid', 'boot_reason', 'booted_at', 'outage_started_at', 'outage_ended_at', 'outage_cause']);
        });
    }
};
