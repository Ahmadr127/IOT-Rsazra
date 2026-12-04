<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 20);
            $table->string('state', 20);
            $table->decimal('temperature_in', 5, 2)->nullable();
            $table->decimal('temperature_out', 5, 2)->nullable();
            $table->decimal('delta', 5, 2)->nullable();
            $table->string('details', 255)->nullable();
            $table->timestampTz('received_at');
            $table->index(['device_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_events');
    }
};
