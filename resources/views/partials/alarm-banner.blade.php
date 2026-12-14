{{-- ALARM banner on every page (layouts/app). Lists the ALARMs nobody has
     acknowledged yet; re-rendered by AlarmController::banner for live updates
     (script: partials/alarm-alert). Always present, hidden when empty, so the
     script has something to swap. --}}
@php
    $alarmUser = auth()->user();
    $alarms = $alarmUser?->hasPermission('devices.view') ? \App\Support\ActiveAlarms::unacknowledged() : collect();
    $canAcknowledge = (bool) $alarmUser?->hasPermission('alarms.acknowledge');
@endphp
<div id="alarm-banner"
     data-count="{{ $alarms->count() }}"
     data-events="{{ $alarms->map(fn ($a) => $a['event']?->id ?? 'd'.$a['device']->id)->join(',') }}"
     data-devices='@json($alarms->map(fn ($a) => $a['device']->identifier)->values())'
     @if ($alarms->isNotEmpty()) role="alert" @endif
     class="{{ $alarms->isEmpty() ? 'hidden' : '' }} sticky top-0 z-20 border-b-2 border-red-800 bg-red-600 text-white shadow-md">
    @if ($alarms->isNotEmpty())
        <div class="flex flex-wrap items-start gap-x-4 gap-y-2 px-4 py-2">
            <div class="min-w-0 flex-1 space-y-1.5">
                @foreach ($alarms as $alarm)
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                        <span class="animate-pulse rounded bg-white px-1.5 py-0.5 text-xs font-bold tracking-wide text-red-700">ALARM</span>
                        <span><a href="{{ route('devices.show', $alarm['device']) }}" class="font-semibold underline underline-offset-2 hover:text-red-100">{{ $alarm['device']->name }}</a>
                            – {{ $alarm['sensors'] ? implode(', ', $alarm['sensors']) : ($alarm['event']?->details ?: 'di luar batas') }}</span>
                        @if ($alarm['event'])
                            <span class="font-mono text-xs tabular-nums text-red-100">sejak {{ $alarm['event']->received_at->inDisplayTz()->format('d/m H:i') }}</span>
                        @endif
                        @if ($canAcknowledge && $alarm['event'])
                            <form method="POST" action="{{ route('alarms.acknowledge', $alarm['event']) }}" data-alarm-ack>
                                @csrf
                                <button type="submit" class="rounded border border-white/80 bg-white/10 px-2 py-0.5 text-xs font-semibold hover:bg-white hover:text-red-700 disabled:opacity-50">Sudah ditangani</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="flex items-center gap-3 text-xs">
                <span data-alarm-sound-hint class="hidden">Klik di mana saja di halaman untuk menyalakan bunyi alarm.</span>
                <button type="button" data-alarm-mute aria-pressed="false" class="rounded border border-white/80 px-2 py-0.5 font-semibold hover:bg-white hover:text-red-700">Matikan bunyi</button>
            </div>
        </div>
    @endif
</div>
