<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Before the server has confirmed a first condition, a reading has no state.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_readings', function (Blueprint $table) {
            $table->string('state', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('device_readings', function (Blueprint $table) {
            $table->string('state', 20)->nullable(false)->change();
        });
    }
};
