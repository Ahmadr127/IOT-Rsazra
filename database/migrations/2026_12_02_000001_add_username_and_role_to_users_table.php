<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 64)->nullable();
            $table->string('role', 32)->default('viewer')->index();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });

        $usedUsernames = [];

        DB::table('users')
            ->select(['id', 'email'])
            ->orderBy('id')
            ->chunkById(200, function ($users) use (&$usedUsernames): void {
                foreach ($users as $user) {
                    $base = strtolower(strstr((string) $user->email, '@', true) ?: '');
                    $base = preg_replace('/[^a-z0-9_-]+/', '-', $base) ?? '';
                    $base = trim($base, '-_');
                    $base = $base !== '' ? substr($base, 0, 64) : 'user';

                    $username = $base;
                    $suffix = 2;

                    while (isset($usedUsernames[$username])) {
                        $ending = '-'.$suffix++;
                        $username = substr($base, 0, 64 - strlen($ending)).$ending;
                    }

                    $usedUsernames[$username] = true;

                    DB::table('users')
                        ->where('id', $user->id)
                        ->update(['username' => $username]);
                }
            });

        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 64)->nullable(false)->change();
            $table->unique('username');
        });
    }

    public function down(): void
    {
        DB::table('users')
            ->whereNull('email')
            ->orderBy('id')
            ->chunkById(200, function ($users): void {
                foreach ($users as $user) {
                    DB::table('users')
                        ->where('id', $user->id)
                        ->update(['email' => $user->username.'@accounts.invalid']);
                }
            });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropIndex(['role']);
            $table->dropColumn(['username', 'role']);
        });
    }
};
