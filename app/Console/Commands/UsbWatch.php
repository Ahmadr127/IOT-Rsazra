<?php

namespace App\Console\Commands;

use App\Services\Usb\LocalAgent;
use App\Services\Usb\UsbAgents;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

// "Pasang via USB" for boards plugged into this PC: keeps the local USB agent
// running. Run it next to serve, reverb:start and mqtt:listen. Ctrl+C stops
// it and the agent.
class UsbWatch extends Command
{
    protected $signature = 'usb:watch';

    protected $description = 'Run the USB agent for ESP32 boards plugged into this PC ("Pasang via USB", no agent download needed)';

    private bool $stopping = false;

    public function handle(UsbAgents $agents, LocalAgent $local): int
    {
        $this->listenForStop();
        if ($warning = $local->systemAgentWarning()) {
            $this->warn($warning);
        }

        $configPath = null;
        $backoff = 2.5;
        try {
            while (! $this->stopping) {
                if (! $configPath) {
                    try {
                        [$agent, $token] = $agents->ensureLocal();
                        $configPath = $local->writeConfig($agents->localConfigFile($agent, $token));
                    } catch (Throwable $e) {
                        $this->error('Gagal menyiapkan akun agent lokal di broker MQTT (Mosquitto jalan? MQTT_* di .env benar?): '.$e->getMessage());
                        $this->pause(10);

                        continue;
                    }
                    $this->info('Agent lokal "'.$agent->name.'" siap. Buka halaman Pasang via USB.');
                }

                try {
                    $process = $local->process($configPath, getmypid());
                    $this->line('<fg=gray>'.$process->getCommandLine().'</>');
                    $started = microtime(true);
                    $process->start();
                } catch (Throwable $e) {
                    $this->error('Agent tidak bisa dijalankan: '.$e->getMessage());
                    $this->pause(30);

                    continue;
                }

                $this->follow($process);
                if ($this->stopping) {
                    break;
                }
                $backoff = microtime(true) - $started > 60 ? 5 : min($backoff * 2, 60);
                $this->warn('Agent berhenti (kode '.$process->getExitCode().'); dijalankan lagi dalam '.$backoff.' detik.');
                $this->pause($backoff);
            }
        } finally {
            // The token in it is replaced on the next start anyway.
            $local->forgetConfig();
        }
        $this->info('usb:watch berhenti.');

        return self::SUCCESS;
    }

    /** Streams the agent's output until it exits or Ctrl+C. */
    private function follow(Process $process): void
    {
        while ($process->isRunning()) {
            $this->relay($process);
            if ($this->stopping) {
                // The agent got the Ctrl+C too: give it a moment to tell the
                // website it is offline before it is killed.
                $deadline = microtime(true) + 5;
                while ($process->isRunning() && microtime(true) < $deadline) {
                    usleep(100_000);
                    $this->relay($process);
                }
                $process->stop(2);
                break;
            }
            usleep(200_000);
        }
        $this->relay($process);
    }

    private function relay(Process $process): void
    {
        $out = $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
        if ($out !== '') {
            $this->output->write($out);
        }
    }

    private function pause(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (! $this->stopping && microtime(true) < $until) {
            usleep(200_000);
        }
    }

    private function listenForStop(): void
    {
        $stop = function () {
            $this->stopping = true;
        };
        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(fn () => $stop());
        } elseif (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, fn () => $stop());
            pcntl_signal(SIGTERM, fn () => $stop());
        }
    }
}
