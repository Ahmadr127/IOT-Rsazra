<?php

namespace Tests\Feature;

use App\Models\SensorType;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

// DatabaseSeeder: satu Admin awal dari SEED_ADMIN_PASSWORD, tanpa kata sandi
// bawaan, dilewati kalau Admin sudah ada.
class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_admin_from_config_password(): void
    {
        config(['app.seed_admin_password' => 'rahasia-uji-123']);

        (new DatabaseSeeder)->run();

        $admins = User::query()->where('role', User::ROLE_ADMIN)->get();
        $this->assertCount(1, $admins);
        $this->assertSame('admin', $admins[0]->username);
        $this->assertTrue(Hash::check('rahasia-uji-123', $admins[0]->password));

        // Jenis sensor bawaan dari migration tetap ada.
        $this->assertTrue(SensorType::query()->where('name', 'Suhu')->exists());
        $this->assertTrue(SensorType::query()->where('name', 'Kelembapan')->exists());
    }

    public function test_skips_when_admin_exists(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => User::ROLE_ADMIN]);
        $hash = $admin->password;
        config(['app.seed_admin_password' => 'rahasia-uji-123']);

        (new DatabaseSeeder)->run();

        $this->assertSame(1, User::query()->count());
        $this->assertSame($hash, $admin->fresh()->password);
    }

    public function test_no_admin_without_password(): void
    {
        config(['app.seed_admin_password' => null]);

        (new DatabaseSeeder)->run();

        $this->assertFalse(User::query()->where('role', User::ROLE_ADMIN)->exists());
    }

    public function test_custom_username(): void
    {
        config([
            'app.seed_admin_username' => 'SuperAdmin',
            'app.seed_admin_password' => 'rahasia-uji-123',
        ]);

        (new DatabaseSeeder)->run();

        $admin = User::query()->where('role', User::ROLE_ADMIN)->sole();
        $this->assertSame('superadmin', $admin->username);
        $this->assertTrue(Hash::check('rahasia-uji-123', $admin->password));
    }
}
