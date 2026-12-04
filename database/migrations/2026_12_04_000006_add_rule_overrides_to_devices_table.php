<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Per-device detection rules. NULL means "use the default from the Settings
// page", so existing devices keep their current behaviour.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->decimal('rule_temp_high', 5, 2)->nullable();
            $table->decimal('rule_delta_min', 5, 2)->nullable();
            $table->unsignedInteger('rule_confirm_seconds')->nullable();
            $table->unsignedInteger('rule_clear_seconds')->nullable();
            $table->unsignedInteger('rule_online_timeout_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['rule_temp_high', 'rule_delta_min', 'rule_confirm_seconds', 'rule_clear_seconds', 'rule_online_timeout_seconds']);
        });
    }
};
