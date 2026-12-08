<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// USB agents: small programs on PCs where new boards are plugged in. Each one
// reports its COM ports over MQTT (retained snapshot kept in `ports`) and
// flashes / sets up a board when an admin clicks "Pasang".
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usb_agents', function (Blueprint $table) {
            $table->id();
            $table->string('identifier', 40)->unique();   // broker username, agent-xxxx
            $table->string('name', 80);
            $table->string('token_hash', 64);             // sha256 of the agent token
            $table->boolean('online')->default(false);
            $table->jsonb('ports')->nullable();           // last snapshot from the agent
            $table->string('agent_version', 20)->nullable();
            $table->string('host', 80)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usb_agents');
    }
};
