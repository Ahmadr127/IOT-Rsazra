<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Dashboard</h1>
    </x-slot>

    @php
        $tz = now()->inDisplayTz()->format('T');
        $canManageCharts = Auth::user()->hasPermission('charts.manage');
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

        {{-- Sensor widgets, drawn by each sensor type's "Tampilan" --}}
        @if ($sensorDevices->isNotEmpty())
            <section id="ops-sensors" class="panel">
                <div class="panel-head"><h2 class="panel-title">Sensor</h2><span class="text-[0.6875rem] text-zinc-500">Tampilan diatur per jenis sensor</span></div>
                <div class="panel-body space-y-4">
                    @foreach ($sensorDevices as $d)
                        @php $online = $d->isOnline(); @endphp
                        <div>
                            <p class="mb-2 text-xs"><a href="{{ route('devices.show', $d) }}" class="font-semibold text-zinc-900 hover:text-azra-500">{{ $d->name }}</a>@if ($d->location)<span class="ml-2 text-zinc-500">{{ $d->location }}</span>@endif</p>
                            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                @foreach ($d->channels as $ch)
                                    <x-sensor.widget :device="$d" :channel="$ch" :online="$online" :history="$sensorHistory[$d->id] ?? []" />
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <div class="grid gap-4 xl:grid-cols-3">
            {{-- Trend --}}
            <section id="ops-chart" class="panel xl:col-span-2">
                <script type="application/json" id="chart-data">@json($chart)</script>
                <div class="panel-head">
                    <h2 class="panel-title">Tren{{ $chartDevice ? ' · '.$chartDevice->name : '' }}</h2>
                    <div class="flex items-center gap-3">
                        <span class="font-mono text-[0.6875rem] text-zinc-500"><span id="trend-minutes">{{ $chartMinutes }}</span> menit</span>
                        @if ($chartDevice && $canManageCharts)
                            <button type="button" class="text-xs text-azra-500 hover:text-azra-700 hover:underline" data-chart-settings="{{ json_encode($chartDevice->chartSettingsPayload()) }}" onclick="window.dispatchEvent(new CustomEvent('open-chart-settings', { detail: this }))">Atur grafik</button>
                        @endif
                    </div>
                </div>
                <div class="panel-body">
                    <p id="trend-empty" class="{{ $chart['points'] === 0 ? 'flex' : 'hidden' }} h-64 items-center justify-center text-sm text-zinc-500">Tidak ada pembacaan dalam <span class="trend-minutes-text mx-1">{{ $chartMinutes }}</span> menit terakhir.</p>
                    <div id="trend-wrap" class="h-64 {{ $chart['points'] === 0 ? 'hidden' : '' }}"><canvas id="tempChart" role="img" aria-label="Grafik tren pembacaan sensor"></canvas></div>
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

    <script type="module">
        (() => {
            let chart = null;
            const mono = { family: '"IBM Plex Mono", ui-monospace, monospace', size: 10 };

            // Readings kept by the page, per sensor: Map(epoch ms -> value).
            // They survive a refresh of the panel, so the dense live points
            // (one per reading) merge with the server's thinned history
            // (one per 30 s) instead of being thrown away. Keyed by time, so
            // the same reading from both sides is stored once.
            const store = new Map();
            let storeDevice = null;
            // Server clock minus this browser's clock.
            let clockOffset = 0;

            function chartData() {
                return JSON.parse(document.getElementById('chart-data')?.textContent || '{}');
            }

            const serverNow = () => Date.now() + clockOffset;
            const second = (ms) => Math.floor(ms / 1000) * 1000;

            function remember(key, at, value) {
                if (value === null || value === undefined || !Number.isFinite(at)) return;
                if (!store.has(key)) store.set(key, new Map());
                store.get(key).set(second(at), Number(value));
            }

            // Takes in the history sent with the page (also after a refresh,
            // which is how readings missed while the tab slept or the
            // WebSocket was down come back).
            function absorb(data) {
                if (data.device !== storeDevice) { store.clear(); storeDevice = data.device; }
                if (data.now) clockOffset = data.now - Date.now();
                for (const s of data.series ?? []) {
                    for (const [at, value] of s.data) remember(s.key, at, value);
                }
            }

            // The window is the last N minutes by time, never by point count.
            function prune(windowMs) {
                const from = serverNow() - windowMs;
                for (const points of store.values()) {
                    for (const at of points.keys()) if (at < from) points.delete(at);
                }
            }

            const pointsOf = (key) => [...(store.get(key)?.entries() ?? [])]
                .sort((a, b) => a[0] - b[0])
                .map(([x, y]) => ({ x, y }));

            // A line per shown sensor, then a dashed limit line for each shown
            // sensor that has an upper limit (unless limit lines are off).
            // Colours, hidden sensors and limit lines come from "Atur grafik".
            // Hidden sensors keep their readings in the store.
            function datasetsFor(data) {
                const st = data.settings ?? {};
                const shown = data.series.filter(s => !(st.hidden ?? []).includes(s.key));
                const fallback = @json(\App\Models\Device::CHART_COLORS);
                const color = (s, i) => st.colors?.[s.key] ?? fallback[i % fallback.length];
                const lines = shown.map((s, i) => ({ label: s.label, key: s.key, data: pointsOf(s.key), borderColor: color(s, i), backgroundColor: color(s, i), borderWidth: 1.5, pointRadius: 0, tension: 0.2, spanGaps: true }));
                const limits = st.show_limits === false ? [] : shown.filter(s => s.max !== null).map(s => ({ label: 'Batas ' + s.label, limit: s.max, data: [], borderColor: '#dc2626', borderWidth: 1, borderDash: [4, 4], pointRadius: 0 }));
                return [...lines, ...limits];
            }

            // Fixed Y axis from "Atur grafik", or Chart.js picks it.
            function yRange(data) {
                const st = data.settings ?? {};
                return st.y_mode === 'fixed' ? { min: st.y_min, max: st.y_max } : { min: undefined, max: undefined };
            }

            // Slides the time axis to end now; the line simply ends at the
            // last reading when the device is silent (no empty points).
            function redraw() {
                const data = chartData();
                if (!chart || !data.windowMs) return;
                prune(data.windowMs);
                // "No readings in the last N minutes" while the window is empty.
                const has = (data.series ?? []).some(s => (store.get(s.key)?.size ?? 0) > 0);
                document.getElementById('trend-empty')?.classList.toggle('hidden', has);
                document.getElementById('trend-empty')?.classList.toggle('flex', !has);
                document.getElementById('trend-wrap')?.classList.toggle('hidden', !has);
                const max = serverNow();
                const min = max - data.windowMs;
                chart.options.scales.x.min = min;
                chart.options.scales.x.max = max;
                chart.data.datasets.forEach(ds => {
                    ds.data = ds.key ? pointsOf(ds.key) : [{ x: min, y: ds.limit }, { x: max, y: ds.limit }];
                });
                chart.update('none');
            }

            function renderChart() {
                const canvas = document.getElementById('tempChart');
                const data = chartData();
                if (!data.series) return;
                absorb(data);
                if (!canvas || !window.Chart) return;
                // A label every 5 minutes on the clock (11:35, 11:40, ...).
                const step = 5 * 60000;
                const fiveMinuteTicks = (axis) => {
                    axis.ticks = [];
                    for (let t = Math.ceil(axis.min / step) * step; t <= axis.max; t += step) axis.ticks.push({ value: t });
                };
                const hhmm = v => window.formatViewerTime(v, 'time').slice(0, 5);
                chart = new Chart(canvas, {
                    type: 'line',
                    data: { datasets: datasetsFor(data) },
                    options: {
                        animation: false,
                        maintainAspectRatio: false,
                        parsing: false,
                        interaction: { intersect: false, mode: 'nearest', axis: 'x' },
                        plugins: {
                            legend: { position: 'top', align: 'end', labels: { color: '#52525b', boxWidth: 10, boxHeight: 2, font: mono } },
                            tooltip: {
                                filter: item => Boolean(item.dataset.key),
                                callbacks: { title: items => items.length ? window.formatViewerTime(items[0].parsed.x, 'time') : '' },
                            },
                        },
                        scales: {
                            x: { type: 'linear', afterBuildTicks: fiveMinuteTicks, ticks: { color: '#71717a', font: mono, maxRotation: 0, callback: hhmm }, grid: { display: false }, border: { color: '#e4e4e7' } },
                            y: { ...yRange(data), ticks: { color: '#71717a', font: mono, callback: v => v + (data.unit === '°C' ? '°' : '') }, grid: { color: '#f4f4f5' }, border: { display: false } },
                        },
                    },
                });
                redraw();
            }

            // Each live reading goes into the store at its own time; order of
            // arrival does not matter.
            document.addEventListener('live-refresh:reading', ({ detail }) => {
                const data = chartData();
                if (detail.identifier !== data.device) return;
                const at = Date.parse(detail.live.at);
                for (const s of data.series ?? []) remember(s.key, at, detail.live['ch_' + s.key]);
                redraw();
            });

            // Keep the window moving while nothing arrives.
            setInterval(redraw, 10000);

            // "Atur grafik" saved: fetch the data again (the window may be
            // longer than what the page holds) and draw the chart anew.
            document.addEventListener('chart-settings:saved', async ({ detail }) => {
                const data = chartData();
                if (!data.url || detail.device !== data.device) return;
                let next;
                try {
                    const response = await fetch(data.url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(10000) });
                    if (!response.ok) throw new Error(response.status);
                    next = await response.json();
                } catch (error) {
                    // Server unreachable: apply the settings to what the page has.
                    next = { ...data, settings: detail.settings, minutes: detail.settings.window, windowMs: detail.settings.window * 60000 };
                }
                if (next.device !== chartData().device) return;
                document.getElementById('chart-data').textContent = JSON.stringify(next);
                document.getElementById('trend-minutes').textContent = next.minutes;
                document.querySelectorAll('.trend-minutes-text').forEach(el => { el.textContent = next.minutes; });
                chart?.destroy();
                chart = null;
                renderChart();
            });

            renderChart();
            document.addEventListener('live-refresh:before-swap', () => { chart?.destroy(); chart = null; });
            document.addEventListener('live-refresh:swapped', renderChart);
        })();
    </script>
    @include('partials.live-refresh', ['ids' => ['ops-summary', 'ops-devices', 'ops-sensors', 'ops-chart', 'ops-events']])
    @if ($canManageCharts)
        @include('partials.chart-settings-modal')
    @endif
</x-app-layout>
