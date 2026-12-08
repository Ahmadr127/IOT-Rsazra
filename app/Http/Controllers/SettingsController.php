<?php

namespace App\Http\Controllers;

use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(Settings $settings): View
    {
        return view('settings.edit', [
            'values' => $settings->all(),
            'suggestedHost' => strtolower(gethostname()).'.local',
        ]);
    }

    // System-wide values only; detection rules are set per device.
    public function update(Request $request, Settings $settings): RedirectResponse
    {
        $data = $request->validate([
            'broker_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'broker_port' => ['required', 'integer', 'between:1,65535'],
            'new_device_wifi_ssid' => ['nullable', 'string', 'max:32'],
            // Blank keeps the stored password (it is never sent back to the page).
            'new_device_wifi_password' => ['nullable', 'string', 'max:63'],
            'new_device_wifi_open' => ['sometimes', 'boolean'],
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

        $settings->save($data);

        return redirect()->route('settings.edit')->with('status', 'settings-saved');
    }
}
