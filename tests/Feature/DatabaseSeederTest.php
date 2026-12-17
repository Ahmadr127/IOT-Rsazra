<?php

namespace Tests\Feature;

use App\Models\SensorType;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

// DatabaseSeeder: satu Admin awal (admin / rsazra), dilewati kalau sudah ada
// akun Admin. Diuji langsung (->run()) dan lewat `php artisan db:seed`
// sungguhan, supaya crash di jalur artisan ikut tertangkap.
class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_admin(): void
    {
        // $this->seed() = jalur seeder Laravel (model unguarded). ->run()
        // langsung membuat user tanpa role Admin karena 'role' tidak fillable.
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('role', User::ROLE_ADMIN)->sole();
        $this->assertSame('admin', $admin->username);
        $this->assertTrue(Hash::check('rsazra', $admin->password));

        // Jenis sensor bawaan dari migration tetap ada.
        $this->assertTrue(SensorType::query()->where('name', 'Suhu')->exists());
        $this->assertTrue(SensorType::query()->where('name', 'Kelembapan')->exists());
    }

    public function test_artisan_db_seed_creates_admin(): void
    {
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $admin = User::query()->where('role', User::ROLE_ADMIN)->sole();
        $this->assertSame('admin', $admin->username);
        $this->assertTrue(Hash::check('rsazra', $admin->password));
    }

    public function test_artisan_db_seed_twice_keeps_one_admin(): void
    {
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        $hash = User::query()->where('role', User::ROLE_ADMIN)->sole()->password;

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $admin = User::query()->where('role', User::ROLE_ADMIN)->sole();
        $this->assertSame($hash, $admin->password);
        $this->assertSame(1, User::query()->count());
    }

    public function test_skips_when_admin_exists(): void
    {
        $admin = User::factory()->create(['username' => 'boss', 'role' => User::ROLE_ADMIN]);
        $hash = $admin->password;

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertSame(1, User::query()->count());
        $this->assertSame($hash, $admin->fresh()->password);
        $this->assertFalse(User::query()->where('username', 'admin')->exists());
    }
}
