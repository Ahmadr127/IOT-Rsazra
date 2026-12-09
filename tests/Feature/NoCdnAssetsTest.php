<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Pages must not wait on the internet: fonts, Chart.js and pusher-js come
// from the Vite bundle, so a slow or offline hotspot cannot hold them up.
class NoCdnAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_load_nothing_from_a_cdn(): void
    {
        $this->get('/login')->assertOk()->assertDontSee('https://', false);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]));
        foreach (['/dashboard', '/devices'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('https://', false);
        }
    }
}
