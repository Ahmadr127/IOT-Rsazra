<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Monitoring</h1>
    </x-slot>

    @php
        $fmt = fn ($t) => $t === null ? '—' : number_format($t, 1);
        $tz = now()->inDisplayTz()->format('T');
    @endphp

    <div class="space-y-4">
        {{-- Summary strip --}}
        <section id="ops-summary" class="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-zinc-200 bg-zinc-200 md:grid-cols-5">
            <div class="bg-white px-4 py-3"><p class="metric-label">Perangkat online</p><p class="metric-value">{{ $summary['online'] }}<span class="metric-unit">/ {{ $summary['total'] }}</span></p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Alarm aktif</p><p class="metric-value {{ $summary['alarm'] ? 'text-red-600' : '' }}">{{ $summary['alarm'] }}</p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Sensor fault</p><p class="metric-value {{ $summary['fault'] ? 'text-amber-600' : '' }}">{{ $summary['fault'] }}</p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Event 24 jam</p><p class="metric-value">{{ $summary['events24h'] }}</p></div>
            <div class="col-span-2 bg-white px-4 py-3 md:col-span-1"><p class="metric-label">Diperbarui</p><p class="font-mono text-sm tabular-nums text-zinc-700">{{ now()->inDisplayTz()->format('H:i:s') }} {{ $tz }}</p></div>
        </section>

        {{-- Devices --}}
        <section id="ops-devices" class="panel overflow-hidden">
            <div class="panel-head">
                <h2 class="panel-title">Perangkat</h2>
                <a href="{{ route('devices.index') }}" class="text-xs text-teal-700 hover:underline">Kelola perangkat</a>
            </div>
            @if ($allDevices->isEmpty())
                <p class="panel-body text-sm text-zinc-500">Belum ada perangkat. <a href="{{ route('devices.index') }}" class="text-teal-700 hover:underline">Daftarkan perangkat</a>.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="table-ops">
                        <thead><tr><th>Perangkat</th><th>Lokasi</th><th>Koneksi</th><th>Kondisi</th><th class="text-right">Inlet °C</th><th class="text-right">Outlet °C</th><th class="text-right">ΔT °C</th><th>Terakhir terlihat ({{ $tz }})</th></tr></thead>
                        <tbody>
                            @foreach ($allDevices as $d)
                                @php $c = $conditions[$d->id]; $online = $d->isOnline(); @endphp
                                <tr class="{{ $online ? '' : 'text-zinc-400' }}">
                                    <td><a href="{{ route('devices.show', $d) }}" class="font-mono text-xs font-semibold text-zinc-900 hover:text-teal-700">{{ $d->identifier }}</a><p class="text-xs text-zinc-500">{{ $d->name }}</p></td>
                                    <td class="text-xs text-zinc-600">{{ $d->location ?: '—' }}<span class="block text-[10px] text-zinc-400">batas inlet {{ number_format($d->rules()['temp_high'], 1) }} °C · ΔT min {{ number_format($d->rules()['delta_min'], 1) }} °C</span></td>
                                    <td><span class="status {{ ! $d->is_enabled ? 'status-disabled' : ($online ? 'status-online' : 'status-offline') }}" data-live="{{ $d->identifier }}" data-field="online">{{ ! $d->is_enabled ? 'NONAKTIF' : ($online ? 'ONLINE' : 'OFFLINE') }}</span></td>
                                    <td>@if ($c)<span class="status status-{{ strtolower($c['state']) }}" data-live="{{ $d->identifier }}" data-field="state">{{ $c['state'] }}</span>@else<span class="text-xs text-zinc-400">—</span>@endif</td>
                                    <td class="text-right font-mono tabular-nums"><span data-live="{{ $d->identifier }}" data-field="temperature_in" data-format="1">{{ $fmt($c['temperature_in'] ?? null) }}</span></td>
                                    <td class="text-right font-mono tabular-nums"><span data-live="{{ $d->identifier }}" data-field="temperature_out" data-format="1">{{ $fmt($c['temperature_out'] ?? null) }}</span></td>
                                    <td class="text-right font-mono tabular-nums"><span data-live="{{ $d->identifier }}" data-field="delta" data-format="signed1">{{ isset($c['delta']) ? sprintf('%+.1f', $c['delta']) : '—' }}</span></td>
                                    <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600"><span data-live="{{ $d->identifier }}" data-field="at">{{ $d->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="grid gap-4 xl:grid-cols-3">
            {{-- Trend --}}
            <section id="ops-chart" class="panel xl:col-span-2">
                <script type="application/json" id="chart-data">@json($chart + ['device' => $chartDevice?->identifier, 'maxPoints' => 600, 'limit' => $inletLimit])</script>
                <div class="panel-head">
                    <h2 class="panel-title">Tren suhu{{ $chartDevice ? ' · '.$chartDevice->identifier : '' }}</h2>
                    <span class="font-mono text-[11px] text-zinc-500">{{ $chartMinutes }} menit @if ($inletLimit !== null)· batas inlet {{ number_format($inletLimit, 1) }} °C @endif</span>
                </div>
                <div class="panel-body">
                    @if (count($chart['labels']) === 0)
                        <p class="flex h-64 items-center justify-center text-sm text-zinc-500">Tidak ada pembacaan dalam {{ $chartMinutes }} menit terakhir.</p>
                    @else
                        <div class="h-64"><canvas id="tempChart" role="img" aria-label="Grafik tren suhu inlet dan outlet"></canvas></div>
                    @endif
                </div>
            </section>

            {{-- Event log --}}
            <section id="ops-events" class="panel">
                <div class="panel-head"><h2 class="panel-title">Event terbaru</h2><span class="font-mono text-[11px] text-zinc-500">{{ $tz }}</span></div>
                @if ($recentEvents->isEmpty())
                    <p class="panel-body text-sm text-zinc-500">Belum ada event.</p>
                @else
                    <ul class="max-h-[19rem] divide-y divide-zinc-100 overflow-y-auto">
                        @foreach ($recentEvents as $e)
                            @php $at = $e->received_at->inDisplayTz(); @endphp
                            <li class="flex items-start gap-3 px-4 py-2">
                                <span class="w-16 shrink-0 font-mono text-xs tabular-nums text-zinc-500">{{ $at->format('H:i:s') }}@unless ($at->isToday())<span class="block text-[10px] text-zinc-400">{{ $at->format('d/m') }}</span>@endunless</span>
                                <span class="min-w-0 flex-1">
                                    <span class="status status-{{ strtolower($e->event_type) }}">{{ $e->event_type }}</span>
                                    <span class="ml-1 font-mono text-[11px] text-zinc-500">{{ $e->device?->identifier }}</span>
                                    @if ($e->details)<span class="block truncate text-xs text-zinc-600">{{ $e->details }}</span>@endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
        (() => {
            let chart = null;
            const mono = { family: '"IBM Plex Mono", ui-monospace, monospace', size: 10 };

            function renderChart() {
                const canvas = document.getElementById('tempChart');
                const data = JSON.parse(document.getElementById('chart-data')?.textContent || '{}');
                if (!canvas || !window.Chart) return;
                chart = new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: data.labels,
                        datasets: [
                            { label: 'Inlet', data: data.inlet, borderColor: '#0f766e', backgroundColor: '#0f766e', borderWidth: 1.5, pointRadius: 0, tension: 0.2, spanGaps: true },
                            { label: 'Outlet', data: data.outlet, borderColor: '#71717a', backgroundColor: '#71717a', borderWidth: 1.5, pointRadius: 0, tension: 0.2, spanGaps: true },
                            { label: 'Batas inlet', data: data.labels.map(() => data.limit), borderColor: '#dc2626', borderWidth: 1, borderDash: [4, 4], pointRadius: 0 },
                        ],
                    },
                    options: {
                        animation: false,
                        maintainAspectRatio: false,
                        interaction: { intersect: false, mode: 'index' },
                        plugins: { legend: { position: 'top', align: 'end', labels: { color: '#52525b', boxWidth: 10, boxHeight: 2, font: mono } } },
                        scales: {
                            x: { ticks: { color: '#71717a', font: mono, maxTicksLimit: 8, maxRotation: 0 }, grid: { display: false }, border: { color: '#e4e4e7' } },
                            y: { ticks: { color: '#71717a', font: mono, callback: v => v + '°' }, grid: { color: '#f4f4f5' }, border: { display: false } },
                        },
                    },
                });
            }

            // Append each live reading to the chart without reloading anything.
            document.addEventListener('live-refresh:reading', ({ detail }) => {
                const data = JSON.parse(document.getElementById('chart-data')?.textContent || '{}');
                if (!chart || detail.identifier !== data.device) return;
                chart.data.labels.push(detail.live.time);
                chart.data.datasets[0].data.push(detail.live.temperature_in);
                chart.data.datasets[1].data.push(detail.live.temperature_out);
                chart.data.datasets[2].data.push(data.limit);
                while (chart.data.labels.length > data.maxPoints) {
                    chart.data.labels.shift();
                    chart.data.datasets.forEach(ds => ds.data.shift());
                }
                chart.update('none');
            });

            renderChart();
            document.addEventListener('live-refresh:before-swap', () => { chart?.destroy(); chart = null; });
            document.addEventListener('live-refresh:swapped', renderChart);
        })();
    </script>
    @include('partials.live-refresh', ['ids' => ['ops-summary', 'ops-devices', 'ops-chart', 'ops-events']])
</x-app-layout>
