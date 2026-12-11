<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Probation after registration: a newly registered device must send at least
// one valid sensor value within a short window while online, or the
// registration is cancelled and the board goes back to the lobby
// (App\Services\RegistrationProbation).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            // Set at registration, cleared by the first valid sensor value.
            $table->timestamp('probation_started_at')->nullable();
            // Deadline; null while the device is offline (the clock waits).
            $table->timestamp('probation_until')->nullable();
        });

        // Why a board's last registration was cancelled, shown on its row in
        // "Perangkat baru menunggu". Keyed by MAC: the board comes back with
        // a new lobby claim.
        Schema::create('registration_cancellations', function (Blueprint $table) {
            $table->id();
            $table->string('mac_address', 17)->unique();
            $table->string('device_name', 150);
            $table->string('reason', 255);
            $table->timestamp('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_cancellations');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['probation_started_at', 'probation_until']);
        });
    }
};
