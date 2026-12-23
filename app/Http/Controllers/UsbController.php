<?php

namespace App\Http\Controllers;

use App\Models\UsbAgent;
use App\Services\Usb\FirmwareStore;
use App\Services\Usb\UsbAgents;
use App\Services\Usb\UsbInstalls;
use App\Support\DeviceSetup;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

// "Pasang via USB": boards plugged into a PC with the USB agent, and the
// buttons that flash / set them up.
class UsbController extends Controller
{
    public function __construct(private UsbAgents $agents) {}

    public function index(Request $request, FirmwareStore $firmware): View
    {
        // The browsers' stand-in is not a program anyone can start, so it is not listed.
        $all = UsbAgent::query()->where('identifier', '!=', UsbAgent::BROWSER_IDENTIFIER)->orderBy('name')->get();
        $data = [
            // This PC's agent (php artisan usb:watch) first, then the agents
            // installed on other PCs.
            'local' => $all->first(fn (UsbAgent $a) => $a->isLocal()),
            'agents' => $all->reject(fn (UsbAgent $a) => $a->isLocal())->values(),
            'firmware' => $firmware->current(),
            'settingsError' => is_string($error = $this->agents->boardSettings()) ? $error : null,
            'usb' => $this->agents,
            'installs' => app(UsbInstalls::class),
        ];

        // Background refresh only swaps the port list.
        return $request->hasHeader('X-Live-Refresh')
            ? view('usb._agents', $data)
            : view('usb.index', $data);
    }

    public function store(Request $request): View|RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        try {
            [$agent, $token] = $this->agents->create($data['name']);
        } catch (Throwable $e) {
            return back()->withInput()->with('error', 'Gagal membuat akun agent di broker: '.$e->getMessage());
        }

        return $this->showConfig($request, $agent, $token);
    }

    public function regenerate(Request $request, UsbAgent $agent): View|RedirectResponse
    {
        if ($agent->isLocal()) {
            return back()->with('error', 'Agent server ini mendapat token baru sendiri setiap php artisan usb:watch dijalankan.');
        }
        try {
            $token = $this->agents->regenerateToken($agent);
        } catch (Throwable $e) {
            return back()->with('error', 'Gagal mengganti token: '.$e->getMessage());
        }

        return $this->showConfig($request, $agent, $token);
    }

    // The token is shown once, inside agent.json, and never stored in plain.
    private function showConfig(Request $request, UsbAgent $agent, string $token): View
    {
        return view('usb.config', [
            'agent' => $agent,
            'config' => json_encode($this->agents->configFile($agent, $token, $request->root()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'filename' => $this->agents->configFileName($agent),
        ]);
    }

    public function destroy(UsbAgent $agent): RedirectResponse
    {
        if ($agent->isLocal()) {
            return back()->with('error', 'Agent server ini tidak bisa dihapus; hentikan php artisan usb:watch bila tidak dipakai.');
        }
        try {
            $this->agents->delete($agent);
        } catch (Throwable $e) {
            return back()->with('error', 'Gagal menghapus agent: '.$e->getMessage());
        }

        return redirect()->route('usb.index')->with('status', 'Agent dihapus.');
    }

    public function install(Request $request, UsbAgent $agent): RedirectResponse
    {
        $data = $request->validate([
            'port' => ['required', 'string', 'max:32'],
            'kind' => ['required', 'in:install,provision'],
            'erase' => ['sometimes', 'boolean'],
            'force' => ['sometimes', 'boolean'],
        ]);
        try {
            $state = $agent->port($data['port']);
            $installs = app(UsbInstalls::class);
            $known = $data['kind'] === 'install' ? $installs->knownDevice($state['hello'] ?? null) : null;
            // Without "force" the agent leaves a board that holds a login alone.
            if ($known && ($request->boolean('force') || ! ($state['hello']['adopted'] ?? false))) {
                $installs->reinstall($agent, $data['port'], $known, $request->user(), $request->boolean('erase'));

                return back()->with('status', "Pemasangan di {$data['port']} dimulai; papan disambungkan kembali ke \"{$known->name}\" setelah selesai.");
            }
            $this->agents->send($agent, $data['port'], $data['kind'], $request->boolean('erase'), $request->boolean('force'));
            // The board is being set up by hand now: an earlier "Pasang &
            // daftarkan" on this port must not register it.
            $installs->cancel($agent, $data['port']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', $data['kind'] === 'install'
            ? "Pemasangan di {$data['port']} dimulai."
            : "Pengaturan dikirim ke {$data['port']}.");
    }

    // "Pasang & daftarkan": flash the board on this port, then register it
    // under the typed name and location once it shows up (done by mqtt:listen).
    public function installAndRegister(Request $request, UsbAgent $agent, UsbInstalls $installs): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'port' => ['required', 'string', 'max:32'],
            'name' => DeviceSetup::nameRules(),
            'location' => DeviceSetup::LOCATION_RULES,
            'erase' => ['sometimes', 'boolean'],
        ], [], ['name' => 'nama perangkat', 'location' => 'lokasi']);
        if ($validator->fails()) {
            // The list refreshes every 2 s, so the message goes to the top of the page.
            return back()->withInput()->with('error', $validator->errors()->first());
        }
        $data = $validator->validated();
        try {
            $installs->start($agent, $data['port'], trim($data['name']), trim($data['location']), $request->user(), $request->boolean('erase'));
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('status', "Pemasangan di {$data['port']} dimulai; papan didaftarkan sebagai \"".trim($data['name'])."\" (".trim($data['location']).") setelah tersambung.");
    }

    // "Pasang semua": every board without the Azra firmware on this agent.
    // Boards that already run it (lobby or adopted) are left alone.
    public function installAll(Request $request, UsbAgent $agent): RedirectResponse
    {
        $request->validate(['erase' => ['sometimes', 'boolean']]);
        $ports = collect($agent->portList())->filter(fn ($p) => ($p['state'] ?? null) === 'unknown')->pluck('port');
        if ($ports->isEmpty()) {
            return back()->with('error', 'Tidak ada papan kosong / firmware lain untuk dipasang.');
        }
        try {
            foreach ($ports as $port) {
                $this->agents->send($agent, $port, 'install', $request->boolean('erase'));
            }
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Pemasangan dimulai di '.$ports->implode(', ').'.');
    }

    public function probe(Request $request, UsbAgent $agent): RedirectResponse
    {
        $data = $request->validate(['port' => ['required', 'string', 'max:32']]);
        try {
            $this->agents->probe($agent, $data['port']);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }
}
