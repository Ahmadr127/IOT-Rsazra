<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class BootstrapAdmin extends Command
{
    protected $signature = 'iot:bootstrap-admin {username=admin}';

    protected $description = 'Create or reset the initial administrator account';

    public function handle(): int
    {
        $password = $this->secret('Masukkan kata sandi Admin');
        $confirmation = $this->secret('Ulangi kata sandi Admin');

        if (! is_string($password) || $password === '' || ! hash_equals($password, (string) $confirmation)) {
            $this->error('Kata sandi kosong atau konfirmasi tidak cocok.');

            return self::FAILURE;
        }

        $username = strtolower((string) $this->argument('username'));

        if (! preg_match('/^[a-z0-9_-]{1,64}$/', $username)) {
            $this->error('Nama pengguna hanya boleh berisi huruf kecil, angka, garis bawah, dan tanda hubung.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($username, $password): void {
            $user = User::query()->firstOrNew(['username' => $username]);

            if (! $user->exists) {
                $user->name = $username;
            }

            $user->password = Hash::make($password);
            $user->role = User::ROLE_ADMIN;
            // Recovery path: also re-enables the account and skips the forced change.
            $user->disabled_at = null;
            $user->must_change_password = false;
            $user->save();
        });

        $this->info("Akun Admin '{$username}' siap digunakan.");

        return self::SUCCESS;
    }
}
