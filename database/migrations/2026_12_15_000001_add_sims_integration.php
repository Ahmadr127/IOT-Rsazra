<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Integrasi SIMS": the board itself logs into SIMS and sends its readings
// at the morning and afternoon slots (App\Services\SimsIntegration). Each
// device has its own SIMS account; each sensor maps to one SIMS
// parameter_suhu_id. Base URL and schedule are system settings.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->boolean('sims_enabled')->default(false);
            $table->string('sims_username', 100)->nullable();
            // Crypt::encryptString, never shown again (like the Wi-Fi password).
            $table->text('sims_password')->nullable();
            $table->unsignedInteger('sims_titik_pantau_id')->nullable();
            $table->unsignedInteger('sims_lokasi_id')->nullable();
            // What the board last reported in /info: config version it uses,
            // clock state and its last attempt (no secrets).
            $table->json('sims_board')->nullable();
            $table->timestamp('sims_board_at')->nullable();
            $table->timestamp('sims_last_success_at')->nullable();
        });

        Schema::table('device_channels', function (Blueprint $table) {
            $table->unsignedInteger('sims_parameter_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_channels', function (Blueprint $table) {
            $table->dropColumn('sims_parameter_id');
        });
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn([
                'sims_enabled', 'sims_username', 'sims_password', 'sims_titik_pantau_id', 'sims_lokasi_id',
                'sims_board', 'sims_board_at', 'sims_last_success_at',
            ]);
        });
    }
};
