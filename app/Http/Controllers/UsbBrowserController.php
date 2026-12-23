<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\UsbInstallIntent;
use App\Services\Mqtt\LobbyLogin;
use App\Services\Settings;
use App\Services\Usb\FirmwareStore;
use App\Services\Usb\UsbAgents;
use App\Services\Usb\UsbInstalls;
use App\Support\BoardDiagnosis;
use App\Support\DeviceSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// "Pasang via USB" without an agent: the admin's browser flashes the board
// plugged into that PC over Web Serial (resources/js/usb-browser) and only
// asks the server for the firmware, the settings and the registration.
//
// Admins only (see routes): the page receives the Wi-Fi and lobby passwords,
// because it writes them to the board itself.
class UsbBrowserController extends Controller
{
    public function __construct(private UsbAgents $agents, private UsbInstalls $installs) {}

    /**
     * What the board on this PC is, from its answer to "AZRA?" (hello), or for
     * a board that did not answer from the MAC in its chip (mac), read just
     * before writing: a registered board is never overwritten without asking.
     */
    public function identify(Request $request): JsonResponse
    {
        $data = $request->validate(['mac' => ['nullable', 'string', 'regex:'.UsbAgents::MAC_REGEX]]);

        return $this->json($this->board($this->hello($request), $data['mac'] ?? null));
    }

    /**
     * The admin clicked: hand out what the page needs to write.
     * register = firmware + settings, then registered under the typed name;
     * reinstall = firmware + settings, then back on the entry the board already
     * has; install = firmware + settings; provision = settings only.
     */
    public function start(Request $request, FirmwareStore $firmware, LobbyLogin $lobby): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:register,reinstall,install,provision'],
            'mac' => ['nullable', 'string', 'regex:'.UsbAgents::MAC_REGEX],
            'name' => ['exclude_unless:mode,register', ...DeviceSetup::nameRules()],
            'location' => ['exclude_unless:mode,register', ...DeviceSetup::LOCATION_RULES],
            'force' => ['sometimes', 'boolean'],
        ], [], ['name' => 'nama perangkat', 'location' => 'lokasi']);
        $hello = $this->hello($request);

        $settings = $this->agents->boardSettings();
        if (is_string($settings)) {
            return $this->refuse($settings);
        }
        // The page knows the MAC of a board that does not answer once it read its chip.
        $mac = $hello['mac'] ?? (isset($data['mac']) ? strtoupper($data['mac']) : null);
        $known = $hello ? $this->installs->knownDevice($hello) : Device::forBoard($mac);
        if ($data['mode'] === 'reinstall' && ! $known) {
            return $this->refuse('Papan ini tidak punya entri di server. Klik Periksa lagi, lalu pasang sebagai perangkat baru.');
        }
        $file = null;
        if ($data['mode'] !== 'provision') {
            $file = $firmware->current();
            if (! $file) {
                return $this->refuse('Belum ada firmware di server. Jalankan php artisan firmware:publish.');
            }
            // Flashing wipes the board's login, which ends a registered device: never without the question.
            $board = $this->board($hello);
            if ($board['kind'] === 'adopted' && $data['mode'] !== 'reinstall' && ($data['mode'] === 'register' || ! $request->boolean('force'))) {
                return $this->refuse("Papan ini sudah terdaftar sebagai {$board['device']['name']}. Pakai Pasang ulang bila memang ingin menggantinya.");
            }
        }

        $intent = null;
        if (in_array($data['mode'], ['register', 'reinstall'], true)) {
            try {
                $intent = $known
                    ? $this->installs->startInBrowser($known->name, $known->location, $request->user(), $mac, $known)
                    : $this->installs->startInBrowser($data['name'], $data['location'], $request->user(), $mac);
            } catch (RuntimeException $e) {
                return $this->refuse($e->getMessage());
            }
        }

        // The board gets the lobby password now: make sure the broker takes it.
        $lobby->ensure();

        return $this->json([
            'install' => $intent ? $this->urls($intent) : null,
            'settings' => $settings,
            'firmware' => $file ? ['version' => $file['version'], 'sha256' => $file['sha256'], 'size' => $file['size']] : null,
        ]);
    }

    public function firmware(FirmwareStore $firmware): BinaryFileResponse
    {
        abort_unless((bool) $firmware->current(), 404);

        return response()->download($firmware->binPath(), 'azra-esp32-generic.bin', [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** The board has its firmware and settings; from here mqtt:listen registers it. */
    public function flashed(Request $request, UsbInstallIntent $intent): JsonResponse
    {
        abort_unless($intent->isFromBrowser(), 404);
        $data = $request->validate(['mac' => ['required', 'string', 'regex:'.UsbAgents::MAC_REGEX]]);
        $this->installs->flashedInBrowser($intent, $data['mac'], $this->hello($request));

        return $this->progress($intent);
    }

    public function failed(Request $request, UsbInstallIntent $intent): JsonResponse
    {
        abort_unless($intent->isFromBrowser(), 404);
        $data = $request->validate(['message' => ['required', 'string', 'max:500']]);
        $this->installs->failedInBrowser($intent, $data['message']);

        return $this->progress($intent);
    }

    /**
     * How far the board got, from the log it prints over USB. A refused login
     * is repaired right here; the board tries again by itself.
     */
    public function diagnosis(Request $request, LobbyLogin $lobby, Settings $settings): JsonResponse
    {
        $data = $request->validate([
            'install' => ['nullable', 'integer'],
            'problem' => ['required', 'in:'.implode(',', BoardDiagnosis::PROBLEMS)],
            'reason' => ['nullable', 'string', 'max:50'],
            'ssid' => ['nullable', 'string', 'max:64'],
            'server' => ['nullable', 'string', 'max:150'],
        ]);
        $diagnosis = new BoardDiagnosis(
            $data['problem'],
            $data['reason'] ?? null,
            $data['ssid'] ?? (string) $settings->get('new_device_wifi_ssid'),
            $data['server'] ?? $settings->get('broker_host').':'.$settings->get('broker_port'),
            $data['problem'] === 'login' ? $lobby->ensure() : null,
        );
        $intent = isset($data['install']) ? UsbInstallIntent::query()->find($data['install']) : null;
        if ($intent?->isFromBrowser()) {
            $this->installs->diagnosed($intent, $diagnosis);
        }

        return $this->json(['message' => $diagnosis->message()]);
    }

    /** Polled by the page while the board joins Wi-Fi and is registered. */
    public function show(UsbInstallIntent $intent): JsonResponse
    {
        return $this->progress($intent);
    }

    private function progress(UsbInstallIntent $intent): JsonResponse
    {
        return $this->json([
            'status' => $intent->status,
            'open' => $intent->isOpen() || $intent->status === 'registering',
            'html' => view('usb._install_steps', ['intent' => $intent, 'steps' => $this->installs->steps($intent)])->render(),
        ]);
    }

    /**
     * The board's "AZRA?" answer and how many seconds ago the page read it: the
     * board may have been registered since (UsbAgents::describe).
     *
     * @return array<string, mixed>|null
     */
    private function hello(Request $request): ?array
    {
        $data = $request->validate(UsbAgents::helloRules('hello') + ['hello_age' => ['nullable', 'integer', 'between:0,86400']]);
        if (empty($data['hello'])) {
            return null;
        }

        return UsbAgents::cleanHello($data['hello']) + ['seen_at' => now()->timestamp - (int) ($data['hello_age'] ?? 0)];
    }

    /** @return array{id: int, show: string, flashed: string, failed: string} */
    private function urls(UsbInstallIntent $intent): array
    {
        return [
            'id' => $intent->id,
            'show' => route('usb.browser.show', $intent),
            'flashed' => route('usb.browser.flashed', $intent),
            'failed' => route('usb.browser.failed', $intent),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $hello
     * @return array{kind: string, device: ?array{name: string, url: string}, known: bool, register_url: ?string, install: ?array<string, int|string>}
     */
    private function board(?array $hello, ?string $mac = null): array
    {
        $info = $this->agents->describe(['port' => '', 'state' => $hello ? 'azra' : 'unknown', 'hello' => $hello, 'job' => null]);
        if (! $hello && $mac && ($device = Device::query()->where('mac_address', strtoupper($mac))->whereNotNull('adopted_at')->first())) {
            $info = array_merge($info, ['kind' => 'adopted', 'device' => $device]);
        }
        $known = $hello ? $this->installs->knownDevice($hello) : Device::forBoard($mac);
        $device = $known ?? $info['device'];
        // The page was reloaded (or closed and opened) while mqtt:listen is still busy with this board.
        $running = isset($hello['mac'])
            ? UsbInstallIntent::query()->whereIn('status', ['waiting', 'detecting', 'registering', 'checking'])
                ->where('mac_address', $hello['mac'])->latest('id')->first()
            : null;

        return [
            'kind' => $info['kind'],
            // Also set for a board that has an entry but lost its login (kind is not "adopted" then).
            'device' => $device ? ['name' => $device->name, 'url' => route('devices.show', $device)] : null,
            // Pasang ulang puts it back on that entry; false when another board took the entry over.
            'known' => $known !== null,
            'register_url' => $info['pending']?->isActive() && ! $running ? route('devices.register.create', $info['pending']) : null,
            'install' => $running ? $this->urls($running) : null,
        ];
    }

    private function refuse(string $message): JsonResponse
    {
        return $this->json(['message' => $message], 422);
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private');
    }
}
