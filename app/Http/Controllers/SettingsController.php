<?php

namespace App\Http\Controllers;

use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(Settings $settings): View
    {
        return view('settings.edit', [
            'values' => $settings->all(),
            'timezones' => Settings::TIMEZONES,
            'suggestedHost' => strtolower(gethostname()).'.local',
        ]);
    }

    // Rules take effect on the next reading (the listener re-reads settings
    // every few seconds); nothing is sent to the devices.
    public function update(Request $request, Settings $settings): RedirectResponse
    {
        $data = $request->validate([
            'broker_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'broker_port' => ['required', 'integer', 'between:1,65535'],
            'display_timezone' => ['required', Rule::in(array_keys(Settings::TIMEZONES))],
            'online_timeout_seconds' => ['required', 'integer', 'between:30,3600'],
            'temp_high' => ['required', 'numeric', 'between:0,80'],
            'delta_min' => ['required', 'numeric', 'between:0,30'],
            'confirm_seconds' => ['required', 'integer', 'between:1,3600'],
            'clear_seconds' => ['required', 'integer', 'between:1,3600'],
        ]);
        $data['broker_host'] = (string) ($data['broker_host'] ?? '');
        foreach (['broker_port', 'online_timeout_seconds', 'confirm_seconds', 'clear_seconds'] as $key) {
            $data[$key] = (int) $data[$key];
        }
        $data['temp_high'] = (float) $data['temp_high'];
        $data['delta_min'] = (float) $data['delta_min'];

        $settings->save($data);

        return redirect()->route('settings.edit')->with('status', 'settings-saved');
    }
}
