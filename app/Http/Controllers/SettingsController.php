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

    // System-wide values only; detection rules are set per device.
    public function update(Request $request, Settings $settings): RedirectResponse
    {
        $data = $request->validate([
            'broker_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'broker_port' => ['required', 'integer', 'between:1,65535'],
            'display_timezone' => ['required', Rule::in(array_keys(Settings::TIMEZONES))],
        ]);
        $data['broker_host'] = (string) ($data['broker_host'] ?? '');
        $data['broker_port'] = (int) $data['broker_port'];

        $settings->save($data);

        return redirect()->route('settings.edit')->with('status', 'settings-saved');
    }
}
