<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Ryan chose usernames only and deleting accounts instead of disabling them:
// drops the full name and disabled flag added by 2026_12_14_000002.
// must_change_password (admin password reset) stays.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['full_name', 'disabled_at']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('full_name', 255)->nullable();
            $table->timestamp('disabled_at')->nullable();
        });
    }
};
