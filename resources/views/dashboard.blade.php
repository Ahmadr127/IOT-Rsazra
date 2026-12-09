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
                <a href="{{ route('devices.index') }}" class="text-xs text-azra-500 hover:underline">Kelola perangkat</a>
            </div>
            @if ($allDevices->isEmpty())
                <p class="panel-body text-sm text-zinc-500">Belum ada perangkat. <a href="{{ route('devices.index') }}" class="text-azra-500 hover:underline">Daftarkan papan baru</a>.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="table-ops">
                        <thead><tr><th>Perangkat</th><th>Lokasi</th><th>Koneksi</th><th>Kondisi</th><th class="text-right">Nilai</th><th>Terakhir terlihat ({{ $tz }})</th></tr></thead>
                        <tbody>
                            @foreach ($allDevices as $d)
                                @php $c = $conditions[$d->id]; $online = $d->isOnline(); @endphp
                                <tr class="{{ $online ? '' : 'text-zinc-400' }}">
                                    <td><a href="{{ route('devices.show', $d) }}" class="font-semibold text-zinc-900 hover:text-azra-500">{{ $d->name }}</a><p class="font-mono text-[0.625rem] text-zinc-400">{{ $d->identifier }}</p></td>
                                    <td class="text-xs text-zinc-600">{{ $d->location ?: '—' }}<span class="block text-[0.625rem] text-zinc-400">{{ $d->sensorSummary() }}</span></td>
                                    <td><x-device.connection-badge :device="$d" live />@if (! $online && ($hint = $d->offlineHint()) && $hint['cause'] === 'network')<span class="block text-[0.625rem] text-zinc-500">kemungkinan jaringan</span>@endif</td>
                                    <td>@if ($c)<x-device.state-badge :state="$c['state']" :identifier="$d->identifier" />@else<span class="text-xs text-zinc-400">—</span>@endif</td>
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

        <div class="grid gap-4 xl:grid-cols-3">
            {{-- Trend --}}
            <section id="ops-chart" class="panel xl:col-span-2">
                <script type="application/json" id="chart-data">@json($chart)</script>
                <div class="panel-head">
                    <h2 class="panel-title">Tren{{ $chartDevice ? ' · '.$chartDevice->name : '' }}</h2>
                    <span class="font-mono text-[0.6875rem] text-zinc-500">{{ $chartMinutes }} menit</span>
                </div>
                <div class="panel-body">
                    @if (count($chart['labels']) === 0)
                        <p class="flex h-64 items-center justify-center text-sm text-zinc-500">Tidak ada pembacaan dalam {{ $chartMinutes }} menit terakhir.</p>
                    @else
                        <div class="h-64"><canvas id="tempChart" role="img" aria-label="Grafik tren pembacaan sensor"></canvas></div>
                    @endif
                </div>
            </section>

            {{-- Event log --}}
            <section id="ops-events" class="panel">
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
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
        (() => {
            let chart = null;
            const mono = { family: '"IBM Plex Mono", ui-monospace, monospace', size: 10 };

            const colors = ['#007774', '#71717a', '#2563eb', '#a16207'];

            // A line per sensor, then a dashed limit line for each sensor that has an upper limit.
            function datasetsFor(data) {
                const lines = data.series.map((s, i) => ({ label: s.label, key: s.key, data: s.data, borderColor: colors[i % colors.length], backgroundColor: colors[i % colors.length], borderWidth: 1.5, pointRadius: 0, tension: 0.2, spanGaps: false }));
                const limits = data.series.filter(s => s.max !== null).map(s => ({ label: 'Batas ' + s.label, limit: s.max, data: data.labels.map(() => s.max), borderColor: '#dc2626', borderWidth: 1, borderDash: [4, 4], pointRadius: 0 }));
                return [...lines, ...limits];
            }

            function renderChart() {
                const canvas = document.getElementById('tempChart');
                const data = JSON.parse(document.getElementById('chart-data')?.textContent || '{}');
                if (!canvas || !window.Chart) return;
                chart = new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: data.labels,
                        datasets: datasetsFor(data),
                    },
                    options: {
                        animation: false,
                        maintainAspectRatio: false,
                        interaction: { intersect: false, mode: 'index' },
                        plugins: { legend: { position: 'top', align: 'end', labels: { color: '#52525b', boxWidth: 10, boxHeight: 2, font: mono } } },
                        scales: {
                            x: { ticks: { color: '#71717a', font: mono, maxTicksLimit: 8, maxRotation: 0 }, grid: { display: false }, border: { color: '#e4e4e7' } },
                            y: { ticks: { color: '#71717a', font: mono, callback: v => v + (data.unit === '°C' ? '°' : '') }, grid: { color: '#f4f4f5' }, border: { display: false } },
                        },
                    },
                });
            }

            function pushPoint(at, live) {
                const data = JSON.parse(document.getElementById('chart-data')?.textContent || '{}');
                chart.data.labels.push(window.formatViewerTime(at, 'time'));
                chart.data.datasets.forEach(ds => ds.data.push(ds.key ? (live ? (live['ch_' + ds.key] ?? null) : null) : ds.limit));
                while (chart.data.labels.length > data.maxPoints) {
                    chart.data.labels.shift();
                    chart.data.datasets.forEach(ds => ds.data.shift());
                }
                chart.update('none');
            }

            // Append each live reading to the chart without reloading anything.
            let lastHeardAt = null;
            document.addEventListener('live-refresh:reading', ({ detail }) => {
                const data = JSON.parse(document.getElementById('chart-data')?.textContent || '{}');
                if (!chart || detail.identifier !== data.device) return;
                lastHeardAt = Date.now();
                pushPoint(detail.live.at, detail.live);
            });

            // A silent device breaks the line right away: every 30 s without
            // readings past the offline limit adds an empty point, so the time
            // axis keeps running and the gap grows.
            setInterval(() => {
                const data = JSON.parse(document.getElementById('chart-data')?.textContent || '{}');
                if (!chart || !data.gapMs) return;
                const last = lastHeardAt ?? (data.lastAt ? Date.parse(data.lastAt) : null);
                if (last === null || Date.now() - last < data.gapMs) return;
                pushPoint(new Date().toISOString(), null);
            }, 30000);

            renderChart();
            document.addEventListener('live-refresh:before-swap', () => { chart?.destroy(); chart = null; });
            document.addEventListener('live-refresh:swapped', () => { lastHeardAt = null; renderChart(); });
        })();
    </script>
    @include('partials.live-refresh', ['ids' => ['ops-summary', 'ops-devices', 'ops-chart', 'ops-events']])
</x-app-layout>
