<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Models\PendingDevice;
use App\Services\DeviceAdoption;
use App\Services\Mqtt\BrokerAccounts;
use App\Support\DeviceSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

class DeviceController extends Controller
{
    public function index(): View
    {
        return view('devices.index', [
            'devices' => Device::query()->with('channels')->orderBy('name')->paginate(15),
            'pending' => PendingDevice::query()->orderByDesc('last_seen_at')->get(),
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

        return view('devices.show', compact('device', 'current', 'recentEvents', 'history'));
    }

    /** Line colours for history series, in channel order. */
    private const SERIES_COLORS = ['#007774', '#71717a', '#2563eb', '#a16207'];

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
        $rows = DB::table('device_channel_hourly')
            ->where('device_id', $device->id)
            ->where('hour', '>=', now()->subMonths(12)->startOfMonth())
            ->orderBy('hour')
            ->get(['channel_key', 'hour', 'value_avg', 'value_max', 'samples'])
            ->map(function ($r) use ($tz) {
                $r->at = Carbon::parse($r->hour)->setTimezone($tz);

                return $r;
            });

        // On/off inputs have no meaningful average; they show in the events.
        $charted = $device->channels->reject->isDigital()->values();
        // With mixed units the axis has none and each line names its own.
        $units = $charted->pluck('unit')->unique();
        $unit = $units->count() === 1 ? $units->first() : ($charted->isEmpty() ? '°C' : '');
        $lines = [];
        foreach ($charted as $i => $channel) {
            $suffix = $unit === '' ? " ({$channel->unit})" : '';
            $lines[] = ['key' => $channel->key, 'label' => "{$channel->label} rata-rata{$suffix}", 'col' => 'value_avg',
                'color' => self::SERIES_COLORS[$i % count(self::SERIES_COLORS)], 'dashed' => false];
            $lines[] = ['key' => $channel->key, 'label' => "{$channel->label} tertinggi{$suffix}", 'col' => 'value_max',
                'color' => self::SERIES_COLORS[$i % count(self::SERIES_COLORS)], 'dashed' => true];
        }

        $offline = ! $device->isOnline();
        $series = function ($rows, string $keyFormat, string $labelFormat, string $unitStep) use ($lines, $unit, $offline, $tz) {
            $groups = $rows->groupBy(fn ($r) => $r->at->format($keyFormat));
            // Every hour / day / month from the first one with data, empty
            // where the device sent nothing, so the line breaks there. While
            // the device is offline the empty part runs up to now.
            if ($groups->isNotEmpty()) {
                $first = $rows->first()->at->copy()->startOf($unitStep);
                $last = $offline ? now()->setTimezone($tz)->startOf($unitStep) : $rows->last()->at->copy()->startOf($unitStep);
                $filled = collect();
                for ($t = $first; $t->lte($last); $t->add(1, $unitStep)) {
                    $key = $t->format($keyFormat);
                    $filled[$key] = $groups[$key] ?? collect([(object) ['at' => $t->copy(), 'channel_key' => null]]);
                }
                $groups = $filled;
            }
            $value = function ($group, string $key, string $col) {
                $g = $group->where('channel_key', $key)->whereNotNull($col);
                if ($g->isEmpty()) {
                    return null;
                }
                if ($col === 'value_max') {
                    return (float) $g->max($col);
                }

                return $g->sum('samples') > 0 ? round($g->sum(fn ($r) => (float) $r->{$col} * $r->samples) / $g->sum('samples'), 2) : null;
            };

            return [
                'labels' => $groups->map(fn ($g) => $g->first()->at->format($labelFormat))->values()->all(),
                'unit' => $unit,
                'datasets' => array_map(fn ($line) => [
                    'label' => $line['label'], 'color' => $line['color'], 'dashed' => $line['dashed'],
                    'data' => $groups->map(fn ($g) => $value($g, $line['key'], $line['col']))->values()->all(),
                ], $lines),
            ];
        };

        return [
            '24h' => $series($rows->filter(fn ($r) => $r->at->gte(now()->subDay()))->values(), 'Y-m-d H', 'H:00', 'hour'),
            '30d' => $series($rows->filter(fn ($r) => $r->at->gte(now()->subDays(30)))->values(), 'Y-m-d', 'd/m', 'day'),
            '12m' => $series($rows, 'Y-m', 'M Y', 'month'),
        ];
    }

    public function edit(Device $device): View
    {
        $device->load('channels');

        return view('devices.edit', [
            'device' => $device,
            'form' => DeviceSetup::formValues($device),
            'probes' => $device->probes(),
            'types' => DeviceSetup::types(),
            'firmware' => $device->firmware_version,
        ]);
    }

    public function update(Request $request, Device $device, DeviceAdoption $adoption): RedirectResponse
    {
        $data = DeviceSetup::validate($request, $device->firmware_version);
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
    public function adoptForm(PendingDevice $pending): View|RedirectResponse
    {
        if (! $pending->isActive()) {
            return $this->inactiveBoard($pending);
        }
        $previous = $pending->previousDevice();

        return view('devices.adopt', [
            'pending' => $pending,
            'previous' => $previous,
            'existing' => Device::query()->orderBy('name')->get(['id', 'identifier', 'name']),
            'device' => new Device,
            'form' => DeviceSetup::formValues(new Device),
            'probes' => $pending->probes(),
            'types' => DeviceSetup::types(),
            'firmware' => $pending->firmware_version,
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
            // The admin only names the device; its technical ID is made here.
            $device = new Device(['identifier' => Device::newIdentifier()]);
            $configure = fn (Device $d) => DeviceSetup::apply($d, $data, $request->boolean('is_enabled', true));
        } else {
            // Another board takes over an existing record: its history,
            // settings and rules stay; only the probes may need choosing again.
            $device = Device::query()->findOrFail((int) $target);
            $configure = fn (Device $d) => null;
        }

        try {
            $device = $adoption->adopt($pending, $device, $configure);
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->with('mqttWarning', 'Pendaftaran gagal, tidak ada yang disimpan: '.$e->getMessage());
        }

        $needsProbes = $device->channels->contains(fn (DeviceChannel $c) => ! $c->isComplete());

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
