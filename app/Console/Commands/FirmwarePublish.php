<?php

namespace App\Console\Commands;

use App\Services\Usb\FirmwareStore;
use Illuminate\Console\Command;
use RuntimeException;

class FirmwarePublish extends Command
{
    protected $signature = 'firmware:publish
        {file : Merged .bin from tools/build-generic.ps1 (firmware repo)}
        {--fw= : Firmware version inside the file, e.g. 2.2.0}';

    protected $description = 'Make a secret-free firmware file available to the USB agents ("Pasang via USB")';

    public function handle(FirmwareStore $store): int
    {
        $version = (string) ($this->option('fw') ?: $this->ask('Firmware version (e.g. 2.2.0)'));
        try {
            $meta = $store->publish((string) $this->argument('file'), $version);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Firmware {$meta['version']} published ({$meta['size']} bytes, sha256 {$meta['sha256']}).");

        return self::SUCCESS;
    }
}
