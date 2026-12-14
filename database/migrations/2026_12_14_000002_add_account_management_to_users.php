<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// User management: full name shown in the UI ("Nama lengkap", username stays
// the login), admin-set temporary password that must be changed at the next
// login, and disabled accounts (cannot log in, sessions end).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('full_name', 255)->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('disabled_at')->nullable();
        });

        // "name" used to be the profile's editable name and defaults to the
        // username: keep a name someone actually typed.
        DB::table('users')
            ->whereColumn('name', '<>', 'username')
            ->update(['full_name' => DB::raw('name')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['full_name', 'must_change_password', 'disabled_at']);
        });
    }
};
