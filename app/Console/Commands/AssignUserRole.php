<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class AssignUserRole extends Command
{
    protected $signature = 'iot:user-role {username} {role : admin, operator, atau viewer}';

    protected $description = 'Menetapkan peran akun pada platform IoT';

    public function handle(): int
    {
        $role = (string) $this->argument('role');

        if (! in_array($role, User::ROLES, true)) {
            $this->error('Peran harus berupa admin, operator, atau viewer.');

            return self::FAILURE;
        }

        $user = User::query()->where('username', $this->argument('username'))->first();

        if (! $user) {
            $this->error('Pengguna tidak ditemukan.');

            return self::FAILURE;
        }

        if ($user->role === User::ROLE_ADMIN && $role !== User::ROLE_ADMIN
            && User::query()->where('role', User::ROLE_ADMIN)->count() <= 1) {
            $this->error('Sistem harus memiliki minimal satu akun admin.');

            return self::FAILURE;
        }

        $user->role = $role;
        $user->save();

        $this->info("Peran {$user->username} berhasil diubah menjadi {$role}.");

        return self::SUCCESS;
    }
}
