<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Data awal untuk instalasi baru: satu akun Admin.
 *
 * Jenis sensor bawaan (Suhu, Tekanan analog, Kelembapan) sudah dibuat oleh
 * migration, jadi tidak diisi di sini. Kata sandi Admin tidak pernah ada di
 * kode: diambil dari SEED_ADMIN_PASSWORD di .env, atau diminta lewat prompt
 * tersembunyi kalau dijalankan interaktif. Aman dijalankan ulang: seeder
 * dilewati kalau sudah ada akun Admin.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (User::query()->where('role', User::ROLE_ADMIN)->exists()) {
            $this->command?->info('Akun Admin sudah ada, seeder dilewati.');

            return;
        }

        $username = strtolower((string) config('app.seed_admin_username', 'admin'));

        // Aturan sama dengan iot:bootstrap-admin.
        if (! preg_match('/^[a-z0-9_-]{1,64}$/', $username)) {
            $this->command?->warn('SEED_ADMIN_USERNAME hanya boleh berisi huruf kecil, angka, garis bawah, dan tanda hubung. Admin tidak dibuat.');

            return;
        }

        $password = (string) config('app.seed_admin_password');

        if ($password === '' && $this->command && $this->command->getInput()->isInteractive()) {
            $password = (string) $this->command->secret("Masukkan kata sandi Admin '{$username}'");
            $confirmation = (string) $this->command->secret('Ulangi kata sandi Admin');

            if ($password !== '' && ! hash_equals($password, $confirmation)) {
                $this->command->error('Konfirmasi kata sandi tidak cocok. Admin tidak dibuat.');

                return;
            }
        }

        if ($password === '') {
            $this->command?->warn("SEED_ADMIN_PASSWORD kosong, Admin tidak dibuat. Jalankan: php artisan iot:bootstrap-admin {$username}");

            return;
        }

        // Sama seperti iot:bootstrap-admin.
        DB::transaction(function () use ($username, $password): void {
            $user = User::query()->firstOrNew(['username' => $username]);

            if (! $user->exists) {
                $user->name = $username;
            }

            $user->password = Hash::make($password);
            $user->role = User::ROLE_ADMIN;
            $user->save();
        });

        $this->command?->info("Akun Admin '{$username}' dibuat.");
    }
}
