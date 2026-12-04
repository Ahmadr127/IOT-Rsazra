<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Detection rules belong to each device; there is no shared default any more.
// Existing devices get the values they were using (the old Settings page
// values, or the starting values when those were never changed), and the
// rule keys are removed from the settings table.
return new class extends Migration
{
    private const START = [
        'temp_high' => 30.0,
        'delta_min' => 3.0,
        'confirm_seconds' => 5,
        'clear_seconds' => 5,
        'online_timeout_seconds' => 120,
    ];

    public function up(): void
    {
        $saved = DB::table('settings')->whereIn('key', array_keys(self::START))->pluck('value', 'key')
            ->map(fn ($json) => json_decode($json, true));

        foreach (self::START as $key => $start) {
            DB::table('devices')->whereNull("rule_{$key}")->update(["rule_{$key}" => $saved[$key] ?? $start]);
        }

        Schema::table('devices', function (Blueprint $table) {
            $table->decimal('rule_temp_high', 5, 2)->default(self::START['temp_high'])->nullable(false)->change();
            $table->decimal('rule_delta_min', 5, 2)->default(self::START['delta_min'])->nullable(false)->change();
            $table->unsignedInteger('rule_confirm_seconds')->default(self::START['confirm_seconds'])->nullable(false)->change();
            $table->unsignedInteger('rule_clear_seconds')->default(self::START['clear_seconds'])->nullable(false)->change();
            $table->unsignedInteger('rule_online_timeout_seconds')->default(self::START['online_timeout_seconds'])->nullable(false)->change();
        });

        DB::table('settings')->whereIn('key', array_keys(self::START))->delete();
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->decimal('rule_temp_high', 5, 2)->default(null)->nullable()->change();
            $table->decimal('rule_delta_min', 5, 2)->default(null)->nullable()->change();
            $table->unsignedInteger('rule_confirm_seconds')->default(null)->nullable()->change();
            $table->unsignedInteger('rule_clear_seconds')->default(null)->nullable()->change();
            $table->unsignedInteger('rule_online_timeout_seconds')->default(null)->nullable()->change();
        });
    }
};
