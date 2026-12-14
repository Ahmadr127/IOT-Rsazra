<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Sudah ditangani": who acknowledged an ALARM event and when. Acknowledging
// silences the banner and beep for that one ALARM (App\Support\ActiveAlarms);
// a later ALARM is a new event row and alerts again.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_events', function (Blueprint $table) {
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            // Name at the time, so the record survives a deleted account.
            $table->string('acknowledged_by_name', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('acknowledged_by');
            $table->dropColumn(['acknowledged_at', 'acknowledged_by_name']);
        });
    }
};
