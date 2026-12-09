{{-- "Kondisi ruangan": NORMAL / ALARM / SENSOR_FAULT, decided from the sensor
     readings. It says nothing about the device itself (that is "Koneksi").
     While the device is ONLINE this is the current condition (solid badge).
     While it is OFFLINE, NONAKTIF or TIDAK DIKETAHUI it is only the last known
     condition: an outlined "Terakhir: X" badge with the time of that reading.
     condition: Device::currentCondition() when the caller already has it.
     live: let live-refresh compare data-state with incoming readings; any
     difference (including "last") makes it re-fetch the page from the server. --}}
@props(['device', 'condition' => false, 'live' => false])
@php
    $condition = $condition === false ? $device->currentCondition() : $condition;
    $state = $condition['state'] ?? null;
    $online = $device->isOnline();
    $current = $state !== null && $online;
    // data-state: what live-refresh compares incoming readings with.
    $liveAttributes = $live ? 'data-live="'.e($device->identifier).'" data-field="state" data-state="'.e($online ? ($state ?? '') : ($state ? 'last' : 'none')).'"' : '';
    if ($state !== null && ! $current) {
        $at = $condition['at']->inDisplayTz();
        $when = $at->isSameDay(now()->inDisplayTz()) ? 'pukul '.$at->format('H:i') : $at->format('d/m/Y H:i');
    }
@endphp
@if ($state === null)
    <span class="text-xs text-zinc-400" {!! $liveAttributes !!}>Belum ada data</span>
@elseif ($current)
    <span class="status status-{{ strtolower($state) }}" {!! $liveAttributes !!}>{{ $state }}</span>
@else
    <span class="inline-flex flex-col items-start gap-0.5" title="Kondisi ruangan terakhir yang diketahui, dari pembacaan sensor {{ $at->format('d/m/Y H:i:s') }}. Perangkat tidak sedang mengirim data." {!! $liveAttributes !!}>
        <span class="status-last status-last-{{ strtolower($state) }}">Terakhir: {{ $state }}</span>
        <span class="font-mono text-[0.625rem] tabular-nums text-zinc-500">{{ $when }}</span>
    </span>
@endif
