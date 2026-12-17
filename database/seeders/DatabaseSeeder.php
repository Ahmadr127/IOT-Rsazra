<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (User::where('role', User::ROLE_ADMIN)->exists()) {
            $this->command?->info('Akun Admin sudah ada.');
            return;
        }

        User::create([
            'name' => 'admin',
            'username' => 'admin',
            'password' => Hash::make('rsazra'),
            'role' => User::ROLE_ADMIN,
        ]);

        $this->command?->info('Admin berhasil dibuat.');
       
    }
}
