<?php

namespace App\Services\Usb;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The USB agent on the PC that runs this website, started by
// `php artisan usb:watch`: where its config goes, how it is started, and
// whether an installed (SYSTEM) agent from an earlier version would fight it
// over the COM ports.
class LocalAgent
{
    /** Name and folder of the agent that installed itself (agent 1.2.x). */
    public const SYSTEM_EXE = 'azra-usb-agent.exe';

    public const SYSTEM_FOLDER = 'RS Azra USB Agent';

    /** Under storage/app/private: git-ignored and not served. */
    public function configPath(): string
    {
        return storage_path('app/private/usb-agent/local-agent.json');
    }

    /** @param array<string, mixed> $config */
    public function writeConfig(array $config): string
    {
        $path = $this->configPath();
        File::ensureDirectoryExists(dirname($path), 0700);
        File::put($path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($path, 0600);

        return $path;
    }

    public function forgetConfig(): void
    {
        File::delete($this->configPath());
    }

    /**
     * The agent process in local mode. USB_AGENT_COMMAND wins; else the
     * agent folder's .venv python (or python on PATH) with azra_agent.py;
     * else the built exe in dist.
     */
    public function process(string $configPath, int $parentPid): Process
    {
        $env = ['PYTHONUNBUFFERED' => '1', 'PYTHONIOENCODING' => 'utf-8'];
        $custom = trim((string) config('usb_agent.command'));
        if ($custom !== '') {
            // Placeholders are quoted by Process itself (paths with spaces).
            $process = Process::fromShellCommandline(
                $custom.' --local --config "${:AZRA_CONFIG}" --parent-pid "${:AZRA_PARENT}"',
                null,
                $env + ['AZRA_CONFIG' => $configPath, 'AZRA_PARENT' => (string) $parentPid],
            );
        } else {
            $dir = (string) config('usb_agent.dir');
            $dir = rtrim(realpath($dir) ?: $dir, '\\/');
            $flags = ['--local', '--config', $configPath, '--parent-pid', (string) $parentPid];
            $script = $dir.DIRECTORY_SEPARATOR.'azra_agent.py';
            $exe = $dir.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'azra-usb-agent'.DIRECTORY_SEPARATOR.self::SYSTEM_EXE;
            if (is_file($script)) {
                $command = [$this->python($dir), '-u', $script, ...$flags];
            } elseif (is_file($exe)) {
                $command = [$exe, ...$flags];
            } else {
                throw new \RuntimeException("Program agent tidak ditemukan di {$dir}. Isi USB_AGENT_DIR atau USB_AGENT_COMMAND di .env.");
            }
            $process = new Process($command, is_dir($dir) ? $dir : null, $env);
        }
        $process->setTimeout(null);

        return $process;
    }

    private function python(string $dir): string
    {
        foreach (['.venv/Scripts/python.exe', '.venv/bin/python'] as $venv) {
            if (is_file($dir.'/'.$venv)) {
                return $dir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $venv);
            }
        }

        return (new ExecutableFinder)->find('python') ?? (new ExecutableFinder)->find('python3') ?? 'python';
    }

    /**
     * An agent installed by agent 1.2.x (scheduled task as SYSTEM) also
     * opens the COM ports. Only reported: removing it needs administrator
     * rights. Null = none found.
     */
    public function systemAgentWarning(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }
        $folder = (getenv('ProgramFiles') ?: 'C:\\Program Files').'\\'.self::SYSTEM_FOLDER;
        $installed = is_file($folder.'\\'.self::SYSTEM_EXE);
        $running = $this->systemAgentRunning();
        if (! $installed && ! $running) {
            return null;
        }
        $exe = $installed ? '"'.$folder.'\\'.self::SYSTEM_EXE.'"' : self::SYSTEM_EXE;

        return ($running
            ? 'Agent USB terpasang (versi lama, berjalan sebagai SYSTEM) masih jalan dan bisa berebut port COM.'
            : "Agent USB versi lama masih terpasang di {$folder}.")
            ." Hapus sekali dari PowerShell sebagai Administrator: {$exe} --uninstall";
    }

    private function systemAgentRunning(): bool
    {
        try {
            $list = new Process(['tasklist', '/FI', 'IMAGENAME eq '.self::SYSTEM_EXE, '/NH', '/FO', 'CSV']);
            $list->setTimeout(15);
            $list->run();

            return stripos($list->getOutput(), self::SYSTEM_EXE) !== false;
        } catch (\Throwable) {
            return false;
        }
    }
}
