<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Models\PendingDevice;
use App\Services\DeviceAdoption;
use App\Services\Mqtt\BrokerAccounts;
use App\Support\DeviceSetup;
use App\Support\SensorDetection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class DeviceController extends Controller
{
    public function index(): View
    {
        // All devices on one page (a hospital has tens, not thousands): the search
        // and filters on the page work in the browser over every row, so paging
        // would hide matches on other pages.
        $devices = Device::query()->with(['channels', 'latestEvent'])->orderBy('name')->get();

        $pending = PendingDevice::query()->orderByDesc('last_seen_at')->get();

        return view('devices.index', [
            'devices' => $devices,
            'locations' => $devices->pluck('location')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'pending' => $pending,
            // Boards a Pasang & daftarkan is registering right now: no Daftarkan for those.
            'autoPending' => app(\App\Services\Usb\UsbInstalls::class)->autoRegisteringPendingIds($pending),
        ]);
    }

    public function show(Request $request, Device $device): View
    {
        $device->load('channels');
        $current = $device->currentCondition();
        $recentEvents = $device->events()->latest('received_at')->limit(20)->get();

        // Background live refreshes only swap the status and event panels,
        // so skip building the long-term history for them.
        $history = $request->hasHeader('X-Live-Refresh') ? [] : $this->history($device);

        // Sensor widgets (also on background refreshes: their colours follow the status).
        $sensorHistory = \App\Support\SensorWidget::history(collect([$device]))[$device->id] ?? [];

        return view('devices.show', compact('device', 'current', 'recentEvents', 'history', 'sensorHistory'));
    }

    /**
     * History per channel from the hourly summaries, in three ranges: last
     * 24 hours per hour, last 30 days per day, last 12 months per month.
     * Every channel shows its average and its highest value.
     *
     * @return array<string, array{labels: list<string>, unit: string, datasets: list<array<string, mixed>>}>
     */
    private function history(Device $device): array
    {
        $tz = config('app.display_timezone');

        // On/off inputs have no meaningful average; they show in the events.
        $charted = $device->channels->reject->isDigital()->values();
        // With mixed units the axis has none and each line names its own.
        $units = $charted->pluck('unit')->unique();
        $unit = $units->count() === 1 ? $units->first() : ($charted->isEmpty() ? '°C' : '');
        $lines = [];
        // Colours, hidden sensors, limit lines and the Y axis come from the
        // device's chart settings ("Atur grafik"), applied by the page.
        foreach ($charted as $channel) {
            $suffix = $unit === '' ? " ({$channel->unit})" : '';
            $lines[] = ['key' => $channel->key, 'label' => "{$channel->label} rata-rata{$suffix}", 'col' => 'avg', 'dashed' => false];
            $lines[] = ['key' => $channel->key, 'label' => "{$channel->label} tertinggi{$suffix}", 'col' => 'max', 'dashed' => true];
        }

        // The database groups the hourly rows into hours, days or months of
        // the display timezone: the average weighted by samples, the highest
        // of the maxima. (Done in PHP before, a year of rows took most of a second.)
        $series = function ($since, string $bucketFormat, string $labelFormat) use ($device, $tz, $lines, $unit) {
            $rows = DB::select(<<<'SQL'
                SELECT channel_key, to_char(hour AT TIME ZONE ?, ?) AS bucket, MIN(hour) AS first_hour,
                       ROUND(SUM(value_avg * samples) FILTER (WHERE value_avg IS NOT NULL)
                             / NULLIF(SUM(samples) FILTER (WHERE value_avg IS NOT NULL), 0), 2) AS avg,
                       MAX(value_max) AS max
                FROM device_channel_hourly
                WHERE device_id = ? AND hour >= ?
                GROUP BY channel_key, bucket
                SQL, [$tz, $bucketFormat, $device->id, $since]);

            // Buckets in time order; a bucket shows when any sensor has a row in it.
            $buckets = [];
            $values = [];
            foreach ($rows as $r) {
                $first = Carbon::parse($r->first_hour);
                if (! isset($buckets[$r->bucket]) || $first->lt($buckets[$r->bucket])) {
                    $buckets[$r->bucket] = $first;
                }
                $values[$r->bucket][$r->channel_key] = $r;
            }
            uasort($buckets, fn ($a, $b) => $a <=> $b);

            return [
                'labels' => array_values(array_map(fn ($at) => $at->setTimezone($tz)->format($labelFormat), $buckets)),
                'unit' => $unit,
                'datasets' => array_map(fn ($line) => [
                    'key' => $line['key'], 'label' => $line['label'], 'dashed' => $line['dashed'],
                    'data' => array_values(array_map(function ($bucket) use ($values, $line) {
                        $v = $values[$bucket][$line['key']]->{$line['col']} ?? null;

                        return $v === null ? null : (float) $v;
                    }, array_keys($buckets))),
                ], $lines),
            ];
        };

        return [
            // Upper alarm limit per sensor, for the dashed limit lines.
            'limits' => $charted->map(fn ($c) => ['key' => $c->key, 'label' => $c->label, 'max' => $c->alarmLimits()[1]])->all(),
            '24h' => $series(now()->subDay(), 'YYYY-MM-DD HH24', 'H:00'),
            '30d' => $series(now()->subDays(30), 'YYYY-MM-DD', 'd/m'),
            '12m' => $series(now()->subMonths(12)->startOfMonth(), 'YYYY-MM', 'M Y'),
        ];
    }

    /** "Atur grafik": save this device's chart settings (admin only). */
    public function updateChartSettings(Request $request, Device $device): JsonResponse
    {
        $device->load('channels');
        // The sensor cards' own looks ("Atur tampilan kartu") stay as they are.
        $cards = $device->savedCardSettings();
        $keys = $device->chartedChannels()->pluck('key')->all();
        if (is_array($request->input('colors'))) {
            $request->merge(['colors' => array_map(fn ($c) => is_string($c) ? strtolower($c) : $c, $request->input('colors'))]);
        }
        $data = $request->validate([
            'y_mode' => ['required', Rule::in(['auto', 'fixed'])],
            'y_min' => ['nullable', 'required_if:y_mode,fixed', 'numeric', 'between:-1000000,1000000'],
            'y_max' => ['nullable', 'required_if:y_mode,fixed', 'numeric', 'between:-1000000,1000000'],
            'show_limits' => ['required', 'boolean'],
            'hidden' => ['present', 'array'],
            'hidden.*' => ['string', 'distinct', Rule::in($keys)],
            'colors' => ['present', 'array'],
            'colors.*' => ['string', Rule::in(array_keys(Device::CHART_PALETTE))],
        ], [
            'y_min.required_if' => 'Isi nilai minimum sumbu Y.',
            'y_max.required_if' => 'Isi nilai maksimum sumbu Y.',
            'hidden.*.in' => 'Sensor tidak dikenal untuk perangkat ini.',
            'colors.*.in' => 'Pilih salah satu warna yang tersedia.',
        ]);
        $fixed = $data['y_mode'] === 'fixed';
        $unknown = array_diff(array_keys($data['colors']), $keys);
        if ($fixed && (float) $data['y_min'] >= (float) $data['y_max']) {
            throw ValidationException::withMessages(['y_max' => 'Nilai maksimum sumbu Y harus lebih besar dari minimum.']);
        }
        if ($unknown) {
            throw ValidationException::withMessages(['colors' => 'Sensor tidak dikenal untuk perangkat ini.']);
        }

        // Only colours that differ from the default are kept, so a sensor
        // keeps following the palette until somebody picks a colour for it.
        $defaults = $device->forceFill(['chart_settings' => null])->chartSettings()['colors'];
        $colors = [];
        foreach ($data['colors'] as $key => $color) {
            if (strtolower($color) !== $defaults[$key]) {
                $colors[$key] = strtolower($color);
            }
        }

        $device->forceFill(['chart_settings' => [
            'y_mode' => $data['y_mode'],
            'y_min' => $fixed ? (float) $data['y_min'] : null,
            'y_max' => $fixed ? (float) $data['y_max'] : null,
            'show_limits' => (bool) $data['show_limits'],
            'hidden' => array_values($data['hidden']),
            'colors' => $colors,
        ] + ($cards !== [] ? ['cards' => $cards] : [])])->save();

        return response()->json(['settings' => $device->chartSettings()]);
    }

    /** "Kembalikan bawaan": back to the default chart settings. */
    public function resetChartSettings(Device $device): JsonResponse
    {
        // The sensor cards' own looks ("Atur tampilan kartu") stay as they are.
        $cards = $device->savedCardSettings();
        $device->forceFill(['chart_settings' => $cards !== [] ? ['cards' => $cards] : null])->save();

        return response()->json(['settings' => $device->load('channels')->chartSettings()]);
    }

    public function edit(Device $device): View
    {
        $device->load('channels');
        $detection = SensorDetection::fromHardware($device->hardware);

        return view('devices.edit', [
            'device' => $device,
            'form' => DeviceSetup::detectedFormValues($device, $detection),
            'probes' => $device->probes(),
            'types' => DeviceSetup::types(),
            'firmware' => $device->firmware_version,
            'detection' => $detection,
            'detectionUrl' => route('devices.detection', $device),
            'reportedAt' => $device->hardware_at,
        ]);
    }

    /** Latest sensor report of a device, for "Deteksi ulang" (the board reports every 30 s). */
    public function detection(Device $device): JsonResponse
    {
        return $this->detectionJson(SensorDetection::fromHardware($device->hardware), $device->hardware_at);
    }

    /** Latest sensor report of a waiting board, for "Deteksi ulang". */
    public function pendingDetection(PendingDevice $pending): JsonResponse
    {
        return $this->detectionJson(SensorDetection::fromHardware($pending->hardware), $pending->last_seen_at, $pending->isActive());
    }

    private function detectionJson(SensorDetection $detection, ?Carbon $seenAt, bool $active = true): JsonResponse
    {
        return response()->json([
            'seen_at' => $seenAt?->toIso8601String(),
            'signature' => $detection->signature(),
            'summary' => $detection->summary(),
            'active' => $active,
        ]);
    }

    public function update(Request $request, Device $device, DeviceAdoption $adoption): RedirectResponse
    {
        $data = DeviceSetup::validate($request, $device->firmware_version, $device);
        $setupChanged = DB::transaction(function () use ($device, $data, $request) {
            $changed = DeviceSetup::apply($device, $data, $request->boolean('is_enabled'));
            if ($changed) {
                $device->forceFill(['config_version' => $device->config_version + 1])->save();
            }

            return $changed;
        });
        // Also resend when the board has not confirmed the current setup yet.
        $warning = $setupChanged || $device->config_version !== $device->applied_config_version
            ? $this->syncBroker(fn () => $adoption->publishConfig($device->fresh('channels')))
            : null;

        return redirect()->route('devices.show', $device)->with('status', 'device-updated')->with('mqttWarning', $warning);
    }

    /** Sends a waiting board the adoption form. */
    public function adoptForm(Request $request, PendingDevice $pending): View|RedirectResponse
    {
        if (! $pending->isActive()) {
            return $this->inactiveBoard($pending);
        }
        $previous = $pending->previousDevice();
        $detection = SensorDetection::fromHardware($pending->hardware);
        // "Deteksi ulang" reloads the page; the name typed so far comes along.
        $device = new Device(['name' => mb_substr((string) $request->query('name', ''), 0, 150)]);

        return view('devices.adopt', [
            'pending' => $pending,
            'previous' => $previous,
            'existing' => Device::query()->orderBy('name')->get(['id', 'identifier', 'name']),
            'device' => $device,
            'form' => DeviceSetup::detectedFormValues(new Device, $detection),
            'probes' => $pending->probes(),
            'types' => DeviceSetup::types(),
            'firmware' => $pending->firmware_version,
            'detection' => $detection,
            'detectionUrl' => route('devices.pending.detection', $pending),
            'reportedAt' => $pending->last_seen_at,
        ]);
    }

    public function adopt(Request $request, PendingDevice $pending, DeviceAdoption $adoption): RedirectResponse
    {
        if (! $pending->isActive()) {
            return $this->inactiveBoard($pending);
        }
        $target = $request->input('target', 'new');
        if ($target === 'new') {
            $data = DeviceSetup::validate($request, $pending->firmware_version);
        } else {
            // Another board takes over an existing record: its history,
            // settings and rules stay; only the probes may need choosing again.
            $existing = Device::query()->findOrFail((int) $target);
        }

        try {
            $device = $target === 'new'
                ? $adoption->adoptNew($pending, $data, $request->boolean('is_enabled', true))
                : $adoption->adopt($pending, $existing, fn (Device $d) => null);
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->with('mqttWarning', 'Pendaftaran gagal, tidak ada yang disimpan: '.$e->getMessage());
        }

        // A replaced board may carry other sensors: its edit page shows which
        // configured ones it does not have and which new ones it found.
        $prefill = SensorDetection::fromHardware($device->hardware)->prefill(DeviceSetup::formValues($device)['channels']);
        $needsProbes = $device->channels->contains(fn (DeviceChannel $c) => ! $c->isComplete())
            || ($target !== 'new' && ($prefill['dropped'] !== [] || $prefill['added'] !== []));

        return redirect()->route($needsProbes ? 'devices.edit' : 'devices.show', $device)
            ->with('status', $needsProbes ? 'device-adopted-needs-setup' : 'device-adopted');
    }

    // A lobby entry that went quiet must not be registered: the board is off
    // or was installed again under a new code, so the login would never
    // reach it and the sensors listed are old.
    private function inactiveBoard(PendingDevice $pending): RedirectResponse
    {
        return redirect()->route('devices.index')->with('mqttWarning',
            "Papan {$pending->mac_address} (kode {$pending->code}) tidak terlihat sejak "
            .$pending->last_seen_at->inDisplayTz()->format('d/m H:i:s')
            .'. Nyalakan papan itu dan tunggu sampai statusnya aktif lagi; papan yang baru dipasang ulang muncul dengan kode baru.');
    }

    /** Hides a waiting board from the list, or shows it again. */
    public function ignore(Request $request, PendingDevice $pending): RedirectResponse
    {
        $pending->update(['ignored' => $request->boolean('ignored')]);

        return back();
    }

    /** "Lepas perangkat": the board returns to the lobby; history stays. */
    public function release(Device $device, DeviceAdoption $adoption): RedirectResponse
    {
        try {
            $adoption->release($device);
        } catch (Throwable $e) {
            report($e);

            return back()->with('mqttWarning', 'Perangkat belum dilepas: '.$e->getMessage());
        }

        return redirect()->route('devices.show', $device)->with('status', 'device-released');
    }

    /** "Hapus": the device and all its history are deleted. */
    public function destroy(Device $device, DeviceAdoption $adoption): RedirectResponse
    {
        try {
            $adoption->delete($device);
        } catch (Throwable $e) {
            report($e);

            return back()->with('mqttWarning', 'Perangkat belum dihapus: '.$e->getMessage());
        }

        return redirect()->route('devices.index')->with('status', 'device-deleted')->with('deletedName', $device->name);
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
}
