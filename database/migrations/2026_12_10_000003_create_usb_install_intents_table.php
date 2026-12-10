<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Pasang & daftarkan": one click flashes the board on a USB port and
// registers it once it shows up in the lobby. Each click is remembered here,
// bound to that port and, after flashing, to the board's MAC and lobby code,
// so the server (mqtt:listen) registers exactly that board and nothing else.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usb_install_intents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usb_agent_id')->constrained()->cascadeOnDelete();
            $table->string('port', 32);
            $table->string('name', 150);                  // "Nama perangkat" typed by the admin
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // flashing -> waiting (for the lobby) -> detecting (sensors) -> registered;
            // or failed / expired.
            $table->string('status', 20)->index();
            $table->string('failed_step', 20)->nullable();
            $table->text('message')->nullable();
            $table->string('mac_address', 17)->nullable();
            $table->string('code', 4)->nullable();        // lobby code reported over USB after flashing
            $table->string('claim', 32)->nullable();      // lobby entry it was matched to
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('flashed_at')->nullable();
            $table->timestamp('lobby_seen_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usb_install_intents');
    }
};
