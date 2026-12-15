<?php

namespace App\Services\Usb;

use App\Services\Settings;
use RuntimeException;

// The firmware file USB agents flash onto new boards: one merged .bin (written
// at 0x0) built with the secret-free "generic" environment. Stored outside the
// public folder; agents download it with their token (/agent-api/firmware).
class FirmwareStore
{
    private const MIN_BYTES = 0x10000 + 1024;

    private const MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(private Settings $settings) {}

    public function binPath(): string
    {
        return storage_path('app/private/firmware/azra-esp32-generic.bin');
    }

    private function metaPath(): string
    {
        return storage_path('app/private/firmware/current.json');
    }

    /** @return array{version: string, sha256: string, size: int, published_at: string}|null */
    public function current(): ?array
    {
        if (! is_file($this->metaPath()) || ! is_file($this->binPath())) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($this->metaPath()), true);

        return is_array($meta) && isset($meta['sha256'], $meta['version'], $meta['size']) ? $meta : null;
    }

    /** @return array{version: string, sha256: string, size: int, published_at: string} */
    public function publish(string $source, string $version): array
    {
        if (! is_file($source)) {
            throw new RuntimeException("File not found: {$source}");
        }
        if (preg_match('/\A[0-9A-Za-z.\-]{1,20}\z/', $version) !== 1) {
            throw new RuntimeException('Version must look like 2.2.0.');
        }
        $bytes = (string) file_get_contents($source);
        $size = strlen($bytes);
        if ($size < self::MIN_BYTES || $size > self::MAX_BYTES) {
            throw new RuntimeException('This does not look like a merged ESP32 image (size).');
        }
        // Merged image: bootloader at 0x1000 and app at 0x10000 both start
        // with the ESP image magic byte.
        if (ord($bytes[0x1000]) !== 0xE9 || ord($bytes[0x10000]) !== 0xE9) {
            throw new RuntimeException('This does not look like a merged ESP32 image (write at 0x0). Use tools/build-generic.ps1.');
        }
        foreach ($this->secrets() as $label => $secret) {
            if (self::containsAsString($bytes, $secret)) {
                throw new RuntimeException("Refused: the file contains the {$label}. Build it with the \"generic\" environment (tools/build-generic.ps1).");
            }
        }

        $dir = dirname($this->binPath());
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($this->binPath().'.part', $bytes);
        rename($this->binPath().'.part', $this->binPath());
        $meta = [
            'version' => $version,
            'sha256' => hash('sha256', $bytes),
            'size' => $size,
            'published_at' => now()->toIso8601String(),
        ];
        file_put_contents($this->metaPath(), json_encode($meta, JSON_PRETTY_PRINT));

        return $meta;
    }

    /**
     * True when $secret is in the image as a string of its own (a compiled-in
     * C string sits between non-text bytes, e.g. its terminating \0). A short
     * password such as "12345678" is also part of the digit tables every
     * firmware has ("0123456789abcdef"); that is not a leak.
     */
    public static function containsAsString(string $bytes, string $secret): bool
    {
        $isText = fn (int $offset) => $offset >= 0 && $offset < strlen($bytes) && ($c = ord($bytes[$offset])) >= 0x20 && $c <= 0x7E;
        for ($at = strpos($bytes, $secret); $at !== false; $at = strpos($bytes, $secret, $at + 1)) {
            if (! $isText($at - 1) && ! $isText($at + strlen($secret))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> passwords that must never be inside a firmware file */
    private function secrets(): array
    {
        $candidates = [
            'lobby password' => (string) config('mqtt.lobby_password'),
            'website broker password' => (string) config('mqtt.password'),
            'Wi-Fi password for new devices' => $this->settings->newDeviceWifiPassword(),
        ];

        // Very short values would match by accident.
        return array_filter($candidates, fn (string $value) => strlen($value) >= 6);
    }
}
