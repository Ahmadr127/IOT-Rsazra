<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Atur tampilan kartu": the look of one sensor card (gauge or small chart)
 * on the Dashboard and the device page, set from the gear button on the card
 * itself (admin only, charts.manage). Stored in the device's chart_settings
 * under 'cards' => [sensor key => ...], apart from the Riwayat settings
 * ("Atur grafik"), which this never changes.
 */
class SensorCardController extends Controller
{
    public function update(Request $request, Device $device, string $key): JsonResponse
    {
        $this->channel($device, $key);
        $data = $request->validate([
            'y_mode' => ['required', Rule::in(['auto', 'fixed'])],
            'y_min' => ['nullable', 'required_if:y_mode,fixed', 'numeric', 'between:-1000000,1000000'],
            'y_max' => ['nullable', 'required_if:y_mode,fixed', 'numeric', 'between:-1000000,1000000'],
            'show_limits' => ['sometimes', 'boolean'],
        ], [
            'y_min.required_if' => 'Isi nilai minimum skala.',
            'y_max.required_if' => 'Isi nilai maksimum skala.',
            'y_min.numeric' => 'Nilai minimum skala harus berupa angka.',
            'y_max.numeric' => 'Nilai maksimum skala harus berupa angka.',
        ]);
        $fixed = $data['y_mode'] === 'fixed';
        if ($fixed && (float) $data['y_min'] >= (float) $data['y_max']) {
            throw ValidationException::withMessages(['y_max' => 'Nilai maksimum skala harus lebih besar dari minimum.']);
        }

        $card = [
            'y_mode' => $data['y_mode'],
            'y_min' => $fixed ? (float) $data['y_min'] : null,
            'y_max' => $fixed ? (float) $data['y_max'] : null,
            'show_limits' => (bool) ($data['show_limits'] ?? true),
        ];
        $cards = $device->savedCardSettings();
        // A card back at the defaults is not stored.
        if ($card === Device::CARD_DEFAULTS) {
            unset($cards[$key]);
        } else {
            $cards[$key] = $card;
        }
        $device->forceFill(['chart_settings' => $device->chartSettingsWithCards($cards)])->save();

        return response()->json(['settings' => $device->cardSettings($key)]);
    }

    /** "Kembalikan bawaan": this card back to the default look. */
    public function reset(Device $device, string $key): JsonResponse
    {
        $this->channel($device, $key);
        $cards = $device->savedCardSettings();
        unset($cards[$key]);
        $device->forceFill(['chart_settings' => $device->chartSettingsWithCards($cards)])->save();

        return response()->json(['settings' => $device->cardSettings($key)]);
    }

    /** The sensor of the card; only gauges and charts have a look to set. */
    private function channel(Device $device, string $key): DeviceChannel
    {
        $channel = $device->channels()->with('sensorType')->where('key', $key)->first();
        abort_if($channel === null || ! in_array($channel->display(), ['gauge', 'chart'], true), 404);

        return $channel;
    }
}
