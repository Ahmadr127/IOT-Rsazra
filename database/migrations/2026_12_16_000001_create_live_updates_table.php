<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Live browser updates without a WebSocket server (Reverb removed): every
// change mqtt:listen or the website makes is one row here, and open pages
// poll GET /live?after=<id> over the normal website port
// (App\Services\LiveFeed). Only the newest rows are kept.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_updates', function (Blueprint $table) {
            $table->id();
            // Device identifier; '' for lobby changes.
            $table->string('identifier', 64)->default('');
            // reading | status | event | alarm | lobby
            $table->string('kind', 16);
            $table->json('live')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_updates');
    }
};
