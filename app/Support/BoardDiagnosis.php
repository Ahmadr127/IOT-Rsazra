<?php

namespace App\Support;

use App\Services\HostWifi;
use App\Services\Mqtt\LobbyLogin;

// How far a freshly set up board got on its way to the server, from its own log
// over USB (resources/js/usb-browser/diagnose.js), and what to tell the admin.
final class BoardDiagnosis
{
    /**
     * wifi = cannot join the Wi-Fi; joined = on the Wi-Fi, server not tried yet;
     * server = no connection to the broker; login = the broker refuses it;
     * online = in the lobby.
     */
    public const PROBLEMS = ['wifi', 'joined', 'server', 'login', 'online'];

    /** @param  ?string  $lobby  only for "login": what LobbyLogin::ensure() found or did about it */
    public function __construct(
        public readonly string $problem,
        public readonly ?string $reason,
        public readonly string $ssid,
        public readonly string $server,
        public readonly ?string $lobby = null,
    ) {}

    /** @return array<string, ?string> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** Which step of "Pasang & daftarkan" it is at. */
    public function step(): string
    {
        return $this->problem === 'wifi' ? 'wifi' : 'server';
    }

    /** While the board keeps trying. */
    public function progress(): string
    {
        return match ($this->problem) {
            'joined' => "Wi-Fi tersambung, menghubungi server {$this->server}...",
            'online' => 'Papan sudah masuk ke server, menunggu kabarnya diterima website...',
            default => $this->message().' Papan masih mencoba...',
        };
    }

    /** What is wrong and what to do about it. */
    public function message(): string
    {
        return match ($this->problem) {
            'wifi' => $this->reason === 'NO_SSID_AVAILABLE'
                ? "Papan tidak menemukan Wi-Fi \"{$this->ssid}\". Pastikan Wi-Fi itu menyala, terjangkau dari papan, memakai 2,4 GHz (ESP32 tidak bisa 5 GHz), dan namanya ditulis persis sama di Pengaturan sistem."
                : "Papan tidak bisa masuk Wi-Fi \"{$this->ssid}\": kemungkinan kata sandinya salah, atau sinyalnya lemah. Periksa kata sandi Wi-Fi di Pengaturan sistem.",
            'joined', 'server' => "Wi-Fi \"{$this->ssid}\" tersambung, tapi papan tidak bisa menjangkau server {$this->server}. Pastikan alamat server di Pengaturan sistem benar, Mosquitto berjalan, dan Wi-Fi itu satu jaringan dengan server.".$this->hostWifi(),
            'login' => 'Wi-Fi tersambung dan server terjangkau, tapi server menolak login papan. '.match ($this->lobby) {
                LobbyLogin::REPAIRED => 'Kata sandi papan baru di server ternyata tidak cocok dan sudah diperbaiki otomatis.',
                LobbyLogin::OK => 'Login papan baru di server sendiri berfungsi, jadi kata sandi di papan ini kemungkinan sudah lama: bila tetap ditolak, klik Kirim setting saja.',
                default => 'Perbaikan otomatis gagal: jalankan php artisan mqtt:setup di server.',
            },
            'online' => 'Papan berhasil masuk ke server, tapi kabarnya tidak sampai ke website. Pastikan php artisan mqtt:listen berjalan, lalu jalankan php artisan mqtt:setup di server.',
        };
    }

    /** The server's own Wi-Fi, when that is a different one (a laptop as server). */
    private function hostWifi(): string
    {
        $host = app(HostWifi::class)->currentSsid();

        return $host !== null && $host !== $this->ssid ? " Laptop server sekarang di Wi-Fi \"{$host}\"." : '';
    }
}
