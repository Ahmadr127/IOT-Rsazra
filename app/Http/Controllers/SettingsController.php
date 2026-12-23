<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\HostWifi;
use App\Services\Settings;
use App\Services\SimsIntegration;
use Illuminate\Support\Facades\Log;
use Throwable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(Settings $settings, HostWifi $hostWifi): View
    {
        $values = $settings->all();
        // The password itself never goes into the page; admins fetch it on demand (revealWifiPassword).
        $values['new_device_wifi_password'] = $values['new_device_wifi_password'] !== '' ? 'stored' : '';

        return view('settings.edit', [
            'values' => $values,
            'suggestedHost' => strtolower(gethostname()).'.local',
            'hostSsid' => $hostWifi->currentSsid(),
            // "Perangkat di SIMS": status, last send and "Kirim pagi" / "Kirim sore" for every device.
            'simsDevices' => Device::query()->with('channels')->orderBy('name')->get(),
        ]);
    }

    // Admin only: the stored Wi-Fi password for new boards, fetched by the eye button.
    public function revealWifiPassword(Settings $settings): JsonResponse
    {
        return response()
            ->json(['password' => $settings->newDeviceWifiPassword()])
            ->header('Cache-Control', 'no-store, private');
    }

    // System-wide values only; detection rules are set per device.
    public function update(Request $request, Settings $settings, SimsIntegration $sims): RedirectResponse
    {
        // A form without the SIMS section (older page, API) keeps the stored schedule.
        $request->mergeIfMissing([
            'sims_enabled' => (bool) $settings->get('sims_enabled'),
            'sims_base_url' => $settings->get('sims_base_url'),
            'sims_time_pagi' => $settings->get('sims_time_pagi'),
            'sims_time_sore' => $settings->get('sims_time_sore'),
        ]);
        $data = $request->validate([
            'broker_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'broker_port' => ['required', 'integer', 'between:1,65535'],
            'new_device_wifi_ssid' => ['nullable', 'string', 'max:32'],
            // Blank keeps the stored password (it is never sent back to the page).
            'new_device_wifi_password' => ['nullable', 'string', 'max:63'],
            'new_device_wifi_open' => ['sometimes', 'boolean'],
            'sims_enabled' => ['sometimes', 'boolean'],
            'sims_base_url' => ['nullable', 'string', 'max:120', 'url:http,https', 'required_if_accepted:sims_enabled'],
            'sims_time_pagi' => ['required', 'date_format:H:i'],
            'sims_time_sore' => ['required', 'date_format:H:i', 'after:sims_time_pagi'],
        ], [
            'sims_base_url.required_if_accepted' => 'Isi alamat SIMS untuk menyalakan integrasi.',
            'sims_time_sore.after' => 'Jam sore harus setelah jam pagi.',
        ]);
        $data['broker_host'] = (string) ($data['broker_host'] ?? '');
        $data['broker_port'] = (int) $data['broker_port'];
        $data['new_device_wifi_ssid'] = (string) ($data['new_device_wifi_ssid'] ?? '');
        $password = (string) ($data['new_device_wifi_password'] ?? '');
        if ($request->boolean('new_device_wifi_open')) {
            $data['new_device_wifi_password'] = '';
        } elseif ($password !== '') {
            $data['new_device_wifi_password'] = Settings::encryptWifiPassword($password);
        } else {
            unset($data['new_device_wifi_password']);
        }
        unset($data['new_device_wifi_open']);
        $data['sims_enabled'] = $request->boolean('sims_enabled');
        $data['sims_base_url'] = rtrim((string) ($data['sims_base_url'] ?? ''), '/');
        if ($data['sims_base_url'] !== '' && SimsIntegration::isLoopback($data['sims_base_url'])) {
            // On the board, 127.0.0.1 is the board itself, not this PC.
            throw \Illuminate\Validation\ValidationException::withMessages(['sims_base_url' => 'Alamat ini dibuka oleh papan, jadi 127.0.0.1/localhost menunjuk ke papan itu sendiri. Pakai IP PC SIMS di jaringan, mis. http://192.168.1.10:8000.']);
        }

        $simsKeys = ['sims_enabled', 'sims_base_url', 'sims_time_pagi', 'sims_time_sore'];
        $simsBefore = array_intersect_key($settings->all(), array_flip($simsKeys));
        $settings->save($data);

        // Boards hold URL and schedule themselves: send them the new values.
        $redirect = redirect()->route('settings.edit')->with('status', 'settings-saved');
        if ($simsBefore != array_intersect_key($settings->all(), array_flip($simsKeys))) {
            try {
                $sims->publishAll();
            } catch (Throwable $e) {
                Log::error('Sending SIMS setup failed: '.$e->getMessage());
                $redirect->with('mqttWarning', 'Pengaturan tersimpan, tetapi broker MQTT tidak terjangkau. Papan menerima pengaturan SIMS saat tersambung lagi.');
            }
        }

        return $redirect;
    }
}
