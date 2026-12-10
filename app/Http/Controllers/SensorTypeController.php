<?php

namespace App\Http\Controllers;

use App\Models\SensorType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

// "Jenis sensor": the sensor types that can be picked in the device form.
// Changing a type only changes what new sensors start with; sensors already
// on a device keep their own copy of the values.
class SensorTypeController extends Controller
{
    public function index(): View
    {
        return view('sensor-types.index', [
            'types' => SensorType::query()
                ->withCount(['channels', 'channels as devices_count' => fn ($q) => $q->select(DB::raw('count(distinct device_id)'))])
                ->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        $type = new SensorType(['driver' => 'analog'] + SensorType::DRIVER_DEFAULTS['analog']);

        return view('sensor-types.form', ['type' => $type]);
    }

    public function store(Request $request): RedirectResponse
    {
        SensorType::query()->create($this->validated($request, new SensorType));

        return redirect()->route('sensor-types.index')->with('status', 'type-created');
    }

    public function edit(SensorType $sensorType): View
    {
        return view('sensor-types.form', ['type' => $sensorType->loadCount('channels')]);
    }

    public function update(Request $request, SensorType $sensorType): RedirectResponse
    {
        $sensorType->update($this->validated($request, $sensorType));

        return redirect()->route('sensor-types.index')->with('status', 'type-updated');
    }

    public function destroy(SensorType $sensorType): RedirectResponse
    {
        // A type in use stays: its sensors and their history refer to it
        // (the foreign key is restrictOnDelete as well).
        $used = $sensorType->channels()->count();
        if ($used > 0) {
            $devices = $sensorType->channels()->distinct()->count('device_id');

            return back()->with('error', "Jenis sensor \"{$sensorType->name}\" tidak dapat dihapus: masih dipakai oleh {$used} sensor di {$devices} perangkat. "
                .'Ganti jenis sensor tersebut atau hapus sensornya di halaman perangkat terlebih dahulu.');
        }
        $sensorType->delete();

        return redirect()->route('sensor-types.index')->with('status', 'type-deleted');
    }

    /** @return array<string, mixed> attributes for the model */
    private function validated(Request $request, SensorType $type): array
    {
        $driver = $request->input('driver');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('sensor_types', 'name')->ignore($type->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'driver' => ['required', Rule::in(array_keys(SensorType::DRIVERS))],
            // Empty = the driver's default display.
            'display' => ['nullable', Rule::in(SensorType::DRIVER_DISPLAYS[$driver] ?? [])],
        ] + match ($driver) {
            'digital' => [
                'pull' => ['required', Rule::in(array_keys(SensorType::PULLS))],
                'active_low' => ['required', 'boolean'],
                'on_label' => ['required', 'string', 'max:30'],
                'off_label' => ['required', 'string', 'max:30'],
                'alarm_when' => ['nullable', Rule::in(array_keys(SensorType::ALARM_WHEN))],
            ],
            default => [
                'unit' => ['required', 'string', 'max:12'],
                'decimals' => ['required', 'integer', 'between:0,3'],
                'rule_min' => ['nullable', 'numeric'],
                'rule_max' => ['nullable', 'numeric'],
                'range_min' => ['nullable', 'numeric'],
                'range_max' => ['nullable', 'numeric'],
            ] + ($driver === 'analog' ? [
                'min' => ['required', 'numeric'],
                'max' => ['required', 'numeric', 'different:min'],
                'v_min' => ['required', 'numeric', 'between:0,5'],
                'v_max' => ['required', 'numeric', 'between:0,5', 'gt:v_min'],
                'divider' => ['required', 'numeric', 'between:1,10'],
            ] : [])
              + ($driver === 'dht' ? ['measure' => ['required', Rule::in(array_keys(SensorType::MEASURES))]] : []),
        }, [
            'v_max.gt' => 'Tegangan maksimum harus lebih besar dari tegangan minimum.',
            'max.different' => 'Nilai maksimum harus berbeda dari nilai minimum.',
            'display.in' => 'Tampilan ini tidak tersedia untuk driver yang dipilih.',
        ]);

        if (isset($data['rule_min'], $data['rule_max']) && (float) $data['rule_min'] >= (float) $data['rule_max']) {
            throw ValidationException::withMessages(['rule_max' => 'Batas maksimum harus lebih besar dari batas minimum.']);
        }
        if (isset($data['range_min'], $data['range_max']) && (float) $data['range_min'] >= (float) $data['range_max']) {
            throw ValidationException::withMessages(['range_max' => 'Rentang maks harus lebih besar dari rentang min.']);
        }
        // Sensors already set up depend on their driver; a different driver is a new type.
        if ($type->exists && $type->driver !== $driver && $type->channels()->exists()) {
            throw ValidationException::withMessages(['driver' => 'Driver tidak dapat diubah karena jenis ini sudah dipakai perangkat. Buat jenis sensor baru.']);
        }

        $settings = match ($driver) {
            'analog' => array_map('floatval', array_intersect_key($data, array_flip(['min', 'max', 'v_min', 'v_max', 'divider']))),
            'digital' => [
                'pull' => $data['pull'], 'active_low' => (bool) $data['active_low'],
                'on_label' => $data['on_label'], 'off_label' => $data['off_label'], 'alarm_when' => $data['alarm_when'] ?? null,
            ],
            'dht' => ['measure' => $data['measure']],
            default => [],
        };

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'driver' => $driver,
            'unit' => $driver === 'digital' ? null : $data['unit'],
            'decimals' => $driver === 'digital' ? 0 : (int) $data['decimals'],
            'settings' => $settings,
            'rule_min' => $driver === 'digital' ? null : ($data['rule_min'] ?? null),
            'rule_max' => $driver === 'digital' ? null : ($data['rule_max'] ?? null),
            'display' => $data['display'] ?? SensorType::defaultDisplay($driver),
            'range_min' => $driver === 'digital' ? null : ($data['range_min'] ?? null),
            'range_max' => $driver === 'digital' ? null : ($data['range_max'] ?? null),
        ];
    }
}
