<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceChannel;
use App\Services\SimsIntegration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

// "Akun SIMS" of one device: the SIMS login the board uses, where its
// readings go (titik pantau, lokasi) and which SIMS parameter each sensor is.
class SimsController extends Controller
{
    /** Suggested SIMS parameter_suhu_id per sensor type name, for a first setup. */
    private const SUGGESTED_PARAMETERS = ['suhu' => 1, 'kelembapan' => 2];

    public function edit(Device $device, SimsIntegration $sims): View
    {
        $device->load('channels');
        $firstSetup = ! filled($device->sims_username);
        $suggested = [];
        foreach ($device->channels as $channel) {
            $name = mb_strtolower($channel->sensorType?->name ?? '');
            $suggested[$channel->id] = $channel->sims_parameter_id
                ?? ($firstSetup ? (self::SUGGESTED_PARAMETERS[$name] ?? null) : null);
        }

        return view('devices.sims', [
            'device' => $device,
            'suggested' => $suggested,
            'firstSetup' => $firstSetup,
            'globallyEnabled' => $sims->globallyEnabled(),
        ]);
    }

    public function update(Request $request, Device $device, SimsIntegration $sims): RedirectResponse
    {
        $device->load('channels');

        if ($request->boolean('remove')) {
            DB::transaction(function () use ($device) {
                $device->forceFill([
                    'sims_enabled' => false, 'sims_username' => null, 'sims_password' => null,
                    'sims_titik_pantau_id' => null, 'sims_lokasi_id' => null, 'sims_board' => null,
                ])->save();
                $device->channels()->update(['sims_parameter_id' => null]);
            });
            $device->load('channels');

            return $this->sendAndBack($device, $sims, 'sims-removed');
        }

        $enabled = $request->boolean('sims_enabled');
        $hasPassword = filled($device->sims_password);
        $data = $request->validate([
            'sims_enabled' => ['sometimes', 'boolean'],
            'sims_username' => ['required', 'string', 'max:100'],
            // Blank keeps the stored password (it is never sent back to the page).
            'sims_password' => [$hasPassword ? 'nullable' : 'required', 'string', 'max:120'],
            'sims_titik_pantau_id' => ['required', 'integer', 'min:1'],
            'sims_lokasi_id' => ['required', 'integer', 'min:1'],
            'parameters' => ['nullable', 'array'],
            'parameters.*' => ['nullable', 'integer', 'min:1', 'distinct'],
        ], [
            'sims_password.required' => 'Isi kata sandi akun SIMS.',
            'parameters.*.distinct' => 'Satu parameter SIMS hanya untuk satu sensor.',
        ]);

        $parameters = [];
        foreach ($device->channels as $channel) {
            $value = $data['parameters'][$channel->id] ?? null;
            $parameters[$channel->id] = $value === null ? null : (int) $value;
        }
        $wrong = [];
        foreach ($device->channels as $channel) {
            $known = SimsIntegration::KNOWN_PARAMETERS[$parameters[$channel->id] ?? 0] ?? null;
            if ($known && ! in_array($channel->unit, $known['units'], true)) {
                $wrong["parameters.{$channel->id}"] = "{$channel->label} ({$channel->unit}) tidak cocok dengan parameter {$parameters[$channel->id]} = {$known['name']}.";
            }
        }
        if ($wrong !== []) {
            throw ValidationException::withMessages($wrong);
        }
        if ($enabled && array_filter($parameters) === []) {
            throw ValidationException::withMessages(['parameters' => 'Pilih parameter SIMS untuk minimal satu sensor.']);
        }

        DB::transaction(function () use ($device, $data, $enabled, $parameters) {
            $fill = [
                'sims_enabled' => $enabled,
                'sims_username' => trim($data['sims_username']),
                'sims_titik_pantau_id' => (int) $data['sims_titik_pantau_id'],
                'sims_lokasi_id' => (int) $data['sims_lokasi_id'],
            ];
            if (filled($data['sims_password'] ?? null)) {
                $fill['sims_password'] = SimsIntegration::encryptPassword($data['sims_password']);
            }
            $device->forceFill($fill)->save();
            $device->channels->each(fn (DeviceChannel $c) => $c->forceFill(['sims_parameter_id' => $parameters[$c->id]])->save());
        });
        $device->load('channels');

        return $this->sendAndBack($device, $sims, 'sims-saved');
    }

    public function test(Request $request, Device $device, SimsIntegration $sims): RedirectResponse
    {
        $slot = $this->slot($request, $sims);
        $device->load('channels');
        // The buttons are on the device page, the Dashboard and in Pengaturan sistem (list of all devices).
        $list = $this->listPage($request);
        $back = $list ? redirect()->to($list) : back();
        $problem = $this->sendTest($device, $sims, $slot);
        if ($problem !== null) {
            return $back->with($list ? 'simsWarning' : 'mqttWarning', 'Tidak dikirim dari '.$device->name.': '.$problem);
        }

        return $back->with('status', 'sims-test-sent')->with('simsTested', [$device->name])->with('simsSlot', $slot);
    }

    // "Semua perangkat" in Pengaturan sistem and on the Dashboard: every device with a SIMS account.
    public function testAll(Request $request, SimsIntegration $sims): RedirectResponse
    {
        $slot = $this->slot($request, $sims);
        $sent = [];
        $skipped = [];
        $devices = Device::query()->whereNotNull('sims_username')->with('channels')->orderBy('name')->get();
        foreach ($devices as $device) {
            $problem = $this->sendTest($device, $sims, $slot);
            if ($problem === null) {
                $sent[] = $device->name;
            } else {
                $skipped[] = $device->name.' ('.$problem.')';
            }
        }

        $redirect = redirect()->to($this->listPage($request) ?? route('settings.edit').'#sims-devices');
        if ($sent !== []) {
            $redirect->with('status', 'sims-test-sent')->with('simsTested', $sent)->with('simsSlot', $slot);
        }
        if ($skipped !== []) {
            $redirect->with('simsWarning', 'Tidak dikirim: '.implode('; ', $skipped));
        } elseif ($devices->isEmpty()) {
            $redirect->with('simsWarning', 'Belum ada perangkat dengan akun SIMS.');
        }

        return $redirect;
    }

    /** The SIMS device list the button was pressed in (form field "from"), or null for the device page. */
    private function listPage(Request $request): ?string
    {
        return match ($request->input('from')) {
            'settings' => route('settings.edit').'#sims-devices',
            'dashboard' => route('dashboard').'#ops-sims',
            default => null,
        };
    }

    /** The pressed button: "pagi" or "sore". A page opened before the choice existed sends none: the slot of this hour. */
    private function slot(Request $request, SimsIntegration $sims): string
    {
        $data = $request->validate(['waktu' => ['nullable', Rule::in(SimsIntegration::SLOTS)]]);

        return $data['waktu'] ?? $sims->clockSlot();
    }

    /** Asks the board to send to SIMS now. Returns why not, or null when sent. */
    private function sendTest(Device $device, SimsIntegration $sims, string $slot): ?string
    {
        $state = $sims->state($device);
        if (in_array($state['state'], ['none', 'off', 'incomplete', 'firmware'], true)) {
            return rtrim($state['text'], '.');
        }
        if (! $device->isOnline()) {
            return 'papan sedang tidak tersambung';
        }
        if (! $sims->canSendTo($device, $slot)) {
            return 'memilih slot '.$slot.' sekarang perlu firmware '.SimsIntegration::MIN_FIRMWARE_SLOT.' (papan '.$device->firmware_version.')';
        }
        try {
            $sims->requestTest($device, $slot);
        } catch (Throwable $e) {
            Log::error("SIMS test for {$device->identifier} failed: ".$e->getMessage());

            return 'broker MQTT tidak terjangkau';
        }

        return null;
    }

    private function sendAndBack(Device $device, SimsIntegration $sims, string $status): RedirectResponse
    {
        $redirect = redirect()->route('devices.show', $device)->with('status', $status);
        try {
            $sims->publish($device);
        } catch (Throwable $e) {
            Log::error("Sending SIMS setup to {$device->identifier} failed: ".$e->getMessage());
            $redirect->with('mqttWarning', 'Tersimpan, tetapi broker MQTT tidak terjangkau. Papan menerima pengaturan SIMS saat tersambung lagi.');
        }

        return $redirect;
    }
}
