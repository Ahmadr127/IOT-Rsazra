<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Registration only exists to create the first Admin on an empty install.
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_user_registers_as_admin(): void
    {
        $this->get('/register')->assertOk();

        $response = $this->post('/register', [
            'username' => 'admin',
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertSame(User::ROLE_ADMIN, User::query()->sole()->role);
    }

    public function test_registration_is_closed_once_a_user_exists(): void
    {
        User::factory()->create();

        $this->get('/register')->assertRedirect(route('login'));
        $this->post('/register', ['username' => 'intruder', 'password' => 'password'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(1, User::query()->count());
    }
}
