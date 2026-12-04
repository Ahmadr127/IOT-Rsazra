<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\Mqtt\BrokerAccounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DeviceController extends Controller
{
    public function index(): View
    {
        return view('devices.index', [
            'devices' => Device::query()->orderBy('name')->paginate(15),
        ]);
    }

    public function create(): View
    {
        return view('devices.create', ['device' => new Device]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $data['is_enabled'] = $request->boolean('is_enabled');
        $token = $this->newToken();
        $data['api_token_hash'] = hash('sha256', $token);

        $device = Device::create($data);

        return redirect()->route('devices.show', $device)
            ->with('status', 'device-created')
            ->with('mqttWarning', $this->syncBroker(fn ($broker) => $broker->syncDevice($device, $token)))
            ->with('issuedDeviceToken', Crypt::encryptString($token))
            ->with('issuedDeviceTokenDeviceId', $device->getKey());
    }

    public function show(Request $request, Device $device): View
    {
        $encryptedToken = $request->session()->pull('issuedDeviceToken');
        $tokenDeviceId = $request->session()->pull('issuedDeviceTokenDeviceId');
        $issuedToken = $tokenDeviceId === $device->getKey() && is_string($encryptedToken)
            ? Crypt::decryptString($encryptedToken)
            : null;

        $current = $device->currentCondition();
        $recentEvents = $device->events()->where('event_type', '!=', 'HEARTBEAT')->latest('received_at')->limit(20)->get();

        // Background live refreshes only swap the status and event panels,
        // so skip building the long-term history for them.
        $history = $request->hasHeader('X-Live-Refresh') ? [] : $this->history($device);

        return view('devices.show', compact('device', 'issuedToken', 'current', 'recentEvents', 'history'));
    }

    /**
     * Temperature history from the hourly summaries, in three ranges:
     * last 24 hours per hour, last 30 days per day, last 12 months per month.
     *
     * @return array<string, array{labels: list<string>, in_avg: list<?float>, out_avg: list<?float>, in_max: list<?float>}>
     */
    private function history(Device $device): array
    {
        $tz = app(\App\Services\Settings::class)->get('display_timezone');
        $rows = DB::table('device_reading_hourly')
            ->where('device_id', $device->id)
            ->where('hour', '>=', now()->subMonths(12)->startOfMonth())
            ->orderBy('hour')
            ->get(['hour', 'temp_in_avg', 'temp_out_avg', 'temp_in_max', 'samples'])
            ->map(function ($r) use ($tz) {
                $r->at = Carbon::parse($r->hour)->setTimezone($tz);

                return $r;
            });

        $series = function ($rows, string $keyFormat, string $labelFormat) {
            $groups = $rows->groupBy(fn ($r) => $r->at->format($keyFormat));
            $weighted = fn ($g, $col) => $g->sum('samples') > 0 && $g->whereNotNull($col)->isNotEmpty()
                ? round($g->sum(fn ($r) => (float) $r->{$col} * $r->samples) / $g->whereNotNull($col)->sum('samples'), 2)
                : null;

            return [
                'labels' => $groups->map(fn ($g) => $g->first()->at->format($labelFormat))->values()->all(),
                'in_avg' => $groups->map(fn ($g) => $weighted($g, 'temp_in_avg'))->values()->all(),
                'out_avg' => $groups->map(fn ($g) => $weighted($g, 'temp_out_avg'))->values()->all(),
                'in_max' => $groups->map(fn ($g) => $g->max('temp_in_max') === null ? null : (float) $g->max('temp_in_max'))->values()->all(),
            ];
        };

        return [
            '24h' => $series($rows->filter(fn ($r) => $r->at->gte(now()->subDay())), 'Y-m-d H', 'H:00'),
            '30d' => $series($rows->filter(fn ($r) => $r->at->gte(now()->subDays(30))), 'Y-m-d', 'd/m'),
            '12m' => $series($rows, 'Y-m', 'M Y'),
        ];
    }

    public function edit(Device $device): View
    {
        return view('devices.edit', compact('device'));
    }

    public function update(Request $request, Device $device): RedirectResponse
    {
        $data = $this->validatedData($request, $device);
        $data['is_enabled'] = $request->boolean('is_enabled');
        $device->update($data);

        return redirect()->route('devices.index')->with('status', 'device-updated');
    }

    public function updateStatus(Request $request, Device $device): RedirectResponse
    {
        $data = $request->validate([
            'is_enabled' => ['required', 'boolean'],
        ]);

        $device->update(['is_enabled' => $data['is_enabled']]);

        return back()->with('status', $device->is_enabled ? 'device-enabled' : 'device-disabled')
            ->with('mqttWarning', $this->syncBroker(fn ($broker) => $broker->setEnabled($device)));
    }

    public function regenerateCredential(Device $device): RedirectResponse
    {
        $token = $this->newToken();
        $device->update(['api_token_hash' => hash('sha256', $token)]);

        return redirect()->route('devices.show', $device)
            ->with('status', 'device-token-regenerated')
            ->with('mqttWarning', $this->syncBroker(fn ($broker) => $broker->syncDevice($device, $token)))
            ->with('issuedDeviceToken', Crypt::encryptString($token))
            ->with('issuedDeviceTokenDeviceId', $device->getKey());
    }

    // Keeps the device's MQTT broker account in step with the website. The
    // website change itself always stands; a broker problem only adds a notice.
    private function syncBroker(callable $change): ?string
    {
        $broker = app(BrokerAccounts::class);
        if (! $broker->isConfigured()) {
            return null;
        }

        try {
            $change($broker);

            return null;
        } catch (Throwable $e) {
            report($e);

            return 'Akun MQTT perangkat belum diperbarui: '.$e->getMessage();
        }
    }

    private function newToken(): string
    {
        do {
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
        } while (Device::query()->where('api_token_hash', $hash)->exists());

        return $token;
    }

    /** @return array<string, mixed> device attributes, including its rule_* columns */
    private function validatedData(Request $request, ?Device $device = null): array
    {
        // The identifier is the device's MQTT username and topic name, so it is
        // fixed once the device exists; an edit never touches it.
        $identifierRules = $device === null
            ? ['identifier' => ['required', 'string', 'max:100', 'alpha_dash', Rule::unique('devices', 'identifier')]]
            : [];

        $data = $request->validate($identifierRules + [
            'name' => ['required', 'string', 'max:150'],
            'device_type' => ['required', 'string', 'max:100', 'alpha_dash'],
            'location' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_enabled' => ['nullable', 'boolean'],
            // Detection rules: every device has its own.
            'temp_high' => ['required', 'numeric', 'between:0,80'],
            'delta_min' => ['required', 'numeric', 'between:0,30'],
            'confirm_seconds' => ['required', 'integer', 'between:1,3600'],
            'clear_seconds' => ['required', 'integer', 'between:1,3600'],
            'online_timeout_seconds' => ['required', 'integer', 'between:30,3600'],
        ]);

        foreach (Device::RULE_KEYS as $key) {
            $data["rule_{$key}"] = $data[$key];
            unset($data[$key]);
        }

        return $data;
    }
}
