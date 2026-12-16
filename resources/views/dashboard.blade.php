<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Dashboard</h1>
    </x-slot>

    @php
        $tz = now()->inDisplayTz()->format('T');
    @endphp

    <div class="space-y-4">
        {{-- Summary strip --}}
        <section id="ops-summary" class="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-zinc-200 bg-zinc-200 md:grid-cols-5">
            {{-- Tiles jump to what they count: data-wall-filter filters the sensor wall, data-jump scrolls (script below). --}}
            <button type="button" data-jump="ops-devices" class="ops-tile" title="Lihat daftar perangkat"><span class="metric-label block">Perangkat online</span><span class="metric-value block">{{ $summary['online'] }}<span class="metric-unit">/ {{ $summary['total'] }}</span></span></button>
            <button type="button" data-wall-filter="ALARM" class="ops-tile" aria-pressed="false" title="Tampilkan hanya sensor ALARM"><span class="metric-label block">Alarm aktif</span><span class="metric-value block {{ $summary['alarm'] ? 'text-red-600' : '' }}">{{ $summary['alarm'] }}</span></button>
            <button type="button" data-wall-filter="SENSOR_FAULT" class="ops-tile" aria-pressed="false" title="Tampilkan hanya sensor SENSOR_FAULT"><span class="metric-label block">Sensor fault</span><span class="metric-value block {{ $summary['fault'] ? 'text-amber-600' : '' }}">{{ $summary['fault'] }}</span></button>
            <button type="button" data-jump="ops-events" class="ops-tile" title="Lihat event terbaru"><span class="metric-label block">Event 24 jam</span><span class="metric-value block">{{ $summary['events24h'] }}</span></button>
            <div class="col-span-2 bg-white px-4 py-3 md:col-span-1"><p class="metric-label">Diperbarui</p><p class="font-mono text-sm tabular-nums text-zinc-700">{{ now()->inDisplayTz()->format('H:i:s') }} {{ $tz }}</p></div>
        </section>

        {{-- Sensor wall: every sensor as a big card, readable from a distance. --}}
        <section id="ops-sensors" style="scroll-margin-top: 5rem" aria-label="Sensor">
            @if ($sensorDevices->isEmpty())
                <p class="panel panel-body text-sm text-zinc-500">Belum ada sensor. <a href="{{ route('devices.index') }}" class="text-azra-500 hover:underline">Kelola perangkat</a>.</p>
            @else
                <div data-wall-filter-bar class="mb-3 hidden items-center justify-between gap-3 rounded-md border border-zinc-200 bg-white px-4 py-2 text-sm">
                    <span>Menampilkan sensor <span data-wall-filter-name class="font-semibold"></span> saja<span data-wall-filter-empty class="hidden text-zinc-500"> · tidak ada saat ini</span></span>
                    <button type="button" data-wall-filter="" class="text-azra-500 hover:underline">Tampilkan semua</button>
                </div>
                {{-- Sorted by the server (DashboardController::STATUS_RANK); live status changes re-sort in the browser. data-order = the order within a status group. --}}
                <div data-sensor-wall class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                    @foreach ($sensorCards as $card)
                        <x-sensor.widget size="wall" :device="$card['device']" :channel="$card['channel']" :online="$card['online']" :history="$sensorHistory[$card['device']->id] ?? []" data-order="{{ $card['order'] }}" />
                    @endforeach
                </div>
            @endif
        </section>

        <div class="grid gap-4 xl:grid-cols-3">
            {{-- Devices --}}
            <section id="ops-devices" style="scroll-margin-top: 5rem" class="panel overflow-hidden xl:col-span-2">
                <div class="panel-head">
                    <h2 class="panel-title">Perangkat</h2>
                    <a href="{{ route('devices.index') }}" class="text-xs text-azra-500 hover:underline">Kelola perangkat</a>
                </div>
                @if ($allDevices->isEmpty())
                    <p class="panel-body text-sm text-zinc-500">Belum ada perangkat. <a href="{{ route('devices.index') }}" class="text-azra-500 hover:underline">Daftarkan papan baru</a>.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table-ops">
                            <thead><tr><th>Perangkat</th><th>Lokasi</th><th>Koneksi</th><th><x-device.condition-heading /></th><th class="text-right">Nilai</th><th>Terakhir terlihat ({{ $tz }})</th></tr></thead>
                            <tbody>
                                @foreach ($allDevices as $d)
                                    @php $c = $conditions[$d->id]; $online = $d->isOnline(); @endphp
                                    <tr class="{{ $online ? '' : 'text-zinc-400' }}">
                                        <td><a href="{{ route('devices.show', $d) }}" class="font-semibold text-zinc-900 hover:text-azra-500">{{ $d->name }}</a><p class="font-mono text-[0.625rem] text-zinc-400">{{ $d->identifier }}</p></td>
                                        <td class="text-xs text-zinc-600">{{ $d->location ?: '—' }}<span class="block text-[0.625rem] text-zinc-400">{{ $d->sensorSummary() }}</span></td>
                                        <td><x-device.connection-badge :device="$d" live />@if (! $online && ($hint = $d->offlineHint()) && $hint['cause'] === 'network')<span class="block text-[0.625rem] text-zinc-500">kemungkinan jaringan</span>@endif</td>
                                        <td><x-device.condition :device="$d" :condition="$c" live /></td>
                                        <td class="text-right font-mono text-xs tabular-nums">
                                            @forelse ($d->channels as $ch)
                                                <span class="ml-3 whitespace-nowrap"><span class="text-zinc-500">{{ $ch->label }}</span> <span data-live="{{ $d->identifier }}" data-field="ch_{{ $ch->key }}" {!! $ch->liveFormatAttributes() !!}>{{ $ch->formatValue($ch->live_value) }}</span> {{ $ch->displayUnit() }}</span>
                                            @empty
                                                —
                                            @endforelse
                                        </td>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600"><span data-live="{{ $d->identifier }}" data-field="at" data-format="datetime">{{ $d->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            {{-- Event log --}}
            <section id="ops-events" style="scroll-margin-top: 5rem" class="panel">
                <div class="panel-head"><h2 class="panel-title">Event terbaru</h2><span class="font-mono text-[0.6875rem] text-zinc-500">{{ $tz }}</span></div>
                @if ($recentEvents->isEmpty())
                    <p class="panel-body text-sm text-zinc-500">Belum ada event.</p>
                @else
                    <ul class="max-h-[19rem] divide-y divide-zinc-100 overflow-y-auto">
                        @foreach ($recentEvents as $e)
                            @php $at = $e->received_at->inDisplayTz(); @endphp
                            <li class="flex items-start gap-3 px-4 py-2">
                                <span class="w-16 shrink-0 font-mono text-xs tabular-nums text-zinc-500">{{ $at->format('H:i:s') }}@unless ($at->isToday())<span class="block text-[0.625rem] text-zinc-400">{{ $at->format('d/m') }}</span>@endunless</span>
                                <span class="min-w-0 flex-1">
                                    <x-device.state-badge :state="$e->event_type" />
                                    <span class="ml-1 text-xs text-zinc-600">{{ $e->device?->name }}</span>
                                    @if ($e->details)<span class="block truncate text-xs text-zinc-600">{{ $e->details }}</span>@endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
        {{-- SIMS: last send per device + "Kirim tes" (same as Pengaturan sistem > Perangkat di SIMS). Hidden when the integration is off or no device sends to SIMS. --}}
        @if ($simsDevices->isNotEmpty())
            @php
                $sims = app(\App\Services\SimsIntegration::class);
                $canTestSims = Auth::user()->hasPermission('devices.manage');
            @endphp
            <section id="ops-sims" style="scroll-margin-top: 5rem" class="panel overflow-hidden">
                <div class="panel-head">
                    <h2 class="panel-title">Kirim ke SIMS</h2>
                    @if ($canTestSims)
                        <form method="POST" action="{{ route('settings.sims.test-all') }}" onsubmit="return confirm('Kirim tes ke SIMS dari semua perangkat yang tersambung? Setiap papan mengirim nilai sensor sekarang ke slot pagi/sore hari ini di SIMS (jadwal tetap berjalan seperti biasa).');">@csrf<input type="hidden" name="from" value="dashboard"><button type="submit" class="btn-secondary">Tes semua</button></form>
                    @endif
                </div>
                @if (session('status') === 'sims-test-sent')
                    <div class="notice-ok mx-4 mt-3">Permintaan tes dikirim ke {{ implode(', ', session('simsTested', [])) }}. Hasilnya muncul di kolom "Terakhir kirim" dalam beberapa detik.</div>
                @endif
                @if (session('simsWarning'))
                    <div class="notice-err mx-4 mt-3">{{ session('simsWarning') }}</div>
                @endif
                <div class="overflow-x-auto">
                    <table class="table-ops">
                        <thead><tr><th>Perangkat</th><th>Status</th><th>Terakhir kirim</th><th>Terakhir berhasil ({{ $tz }})</th>@if ($canTestSims)<th class="col-actions">Aksi</th>@endif</tr></thead>
                        <tbody>
                            @foreach ($simsDevices as $d)
                                @php
                                    $state = $sims->state($d);
                                    $tone = match ($state['state']) { 'active' => 'text-emerald-700', 'none', 'off' => 'text-zinc-500', default => 'text-amber-700' };
                                @endphp
                                <tr data-testid="ops-sims-row-{{ $d->identifier }}">
                                    <td>
                                        <a href="{{ route('devices.show', $d) }}" class="font-semibold text-zinc-900 hover:text-azra-500">{{ $d->name }}</a>
                                        <span class="block text-[0.6875rem] text-zinc-500"><x-device.connection-badge :device="$d" /></span>
                                    </td>
                                    <td class="max-w-xs text-xs {{ $tone }}">{{ $state['text'] }}</td>
                                    <td class="text-xs text-zinc-700">@include('devices._sims-last', ['device' => $d])</td>
                                    <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-700">{{ $d->sims_last_success_at?->inDisplayTz()->format('d/m/Y H:i') ?? '—' }}</td>
                                    @if ($canTestSims)
                                        <td class="col-actions">
                                            @if (in_array($state['state'], ['active', 'clock', 'waiting'], true))
                                                @include('devices._sims-test-form', ['device' => $d, 'from' => 'dashboard'])
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>

    @include('partials.live-refresh', ['ids' => ['ops-summary', 'ops-devices', 'ops-sensors', 'ops-events', 'ops-sims']])
    @include('partials.sensor-wall-sort')
</x-app-layout>
