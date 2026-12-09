<?php

namespace Tests\Feature;

use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    public function test_unknown_url_shows_branded_404(): void
    {
        $this->get('/halaman-yang-tidak-ada-'.uniqid())
            ->assertNotFound()
            ->assertSee('Halaman tidak ditemukan')
            ->assertSee('RS Azra')
            ->assertDontSee('vite', false);
    }

    public function test_unknown_url_still_returns_json_for_api_clients(): void
    {
        $this->getJson('/halaman-yang-tidak-ada-'.uniqid())
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function test_error_views_render_their_text(): void
    {
        $cases = [
            '403' => ['Akses ditolak', 'izin'],
            '419' => ['Sesi kedaluwarsa', 'Muat ulang', 'Login'],
            '429' => ['Terlalu banyak permintaan', 'tunggu sebentar'],
            '500' => ['Terjadi kesalahan di server', 'Hubungi admin'],
            '503' => ['Sedang dalam pemeliharaan', 'sementara tidak tersedia'],
        ];

        foreach ($cases as $code => $texts) {
            $html = view('errors.'.$code)->render();

            $this->assertStringContainsString('>'.$code.'<', $html, "errors.$code shows its code");
            foreach ($texts as $text) {
                $this->assertStringContainsString($text, $html, "errors.$code contains [$text]");
            }
            $this->assertStringNotContainsString('https://', $html, "errors.$code loads nothing from a CDN");
        }
    }

    public function test_server_error_page_hides_exception_details(): void
    {
        $html = view('errors.500', ['exception' => new \RuntimeException('SQLSTATE secret-detail')])->render();

        $this->assertStringNotContainsString('secret-detail', $html);
    }
}
