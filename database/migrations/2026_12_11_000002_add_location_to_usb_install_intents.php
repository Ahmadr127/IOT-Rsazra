<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Pasang & daftarkan" now asks the location too (required on the device
// form); the click keeps it until the board is registered. Nullable: clicks
// made before this have none.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usb_install_intents', function (Blueprint $table) {
            $table->string('location', 150)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('usb_install_intents', function (Blueprint $table) {
            $table->dropColumn('location');
        });
    }
};
