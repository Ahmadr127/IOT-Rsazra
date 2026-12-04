<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm">
            <a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a>
            <span class="text-zinc-300">/</span>
            <h1 class="font-mono font-semibold text-zinc-900">{{ $device->identifier }}</h1>
        </div>
    </x-slot>

    @php
        $temp = fn (?float $t) => $t === null ? '—' : number_format($t, 2);
        $tz = now()->inDisplayTz()->format('T');
        $online = $device->isOnline();
        $canManage = Auth::user()->hasPermission('devices.manage');
    @endphp

    <div class="space-y-4">
        @if (session('status') === 'device-created')
            <div class="notice-ok">Perangkat berhasil didaftarkan.</div>
        @elseif (session('status') === 'device-token-regenerated')
            <div class="notice-warn">Token baru aktif. Token sebelumnya sudah tidak berlaku.</div>
        @elseif (session('status') === 'device-rules-updated')
            <div class="notice-ok">Aturan deteksi perangkat tersimpan dan dipakai mulai pembacaan berikutnya.</div>
        @elseif (session('status') === 'device-enabled')
            <div class="notice-ok">Perangkat diaktifkan.</div>
        @elseif (session('status') === 'device-disabled')
            <div class="notice-warn">Perangkat dinonaktifkan. Perangkat tidak dapat mengirim data.</div>
        @endif
        @if (session('mqttWarning'))
            <div class="notice-err">{{ session('mqttWarning') }}</div>
        @endif

        @if ($issuedToken)
            @include('devices._setup', ['token' => $issuedToken])
        @endif

        {{-- Live status strip --}}
        <section id="device-monitoring" class="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-zinc-200 bg-zinc-200 sm:grid-cols-3 lg:grid-cols-6">
            <div class="bg-white px-4 py-3"><p class="metric-label">Koneksi</p><p class="mt-1.5"><span class="status {{ ! $device->is_enabled ? 'status-disabled' : ($online ? 'status-online' : 'status-offline') }}" data-live="{{ $device->identifier }}" data-field="online">{{ ! $device->is_enabled ? 'NONAKTIF' : ($online ? 'ONLINE' : 'OFFLINE') }}</span></p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Kondisi</p><p class="mt-1.5">@if ($current)<span class="status status-{{ strtolower($current['state']) }}" data-live="{{ $device->identifier }}" data-field="state">{{ $current['state'] }}</span>@else<span class="text-sm text-zinc-400">—</span>@endif</p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Inlet</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="temperature_in" data-format="2">{{ $temp($current['temperature_in'] ?? null) }}</span><span class="metric-unit">°C</span></p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Outlet</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="temperature_out" data-format="2">{{ $temp($current['temperature_out'] ?? null) }}</span><span class="metric-unit">°C</span></p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">ΔT</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="delta" data-format="2">{{ $temp($current['delta'] ?? null) }}</span><span class="metric-unit">°C</span></p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Terakhir terlihat</p><p class="mt-1 font-mono text-sm tabular-nums text-zinc-700"><span data-live="{{ $device->identifier }}" data-field="at">{{ $device->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</span></p><p class="font-mono text-[10px] text-zinc-400">{{ $tz }}</p></div>
        </section>

        {{-- Long-term history from hourly summaries --}}
        <section class="panel" x-data="{ range: '24h' }">
            <script type="application/json" id="history-data">@json($history)</script>
            <div class="panel-head">
                <h2 class="panel-title">Riwayat suhu</h2>
                <div class="flex overflow-hidden rounded border border-zinc-300 text-xs">
                    @foreach (['24h' => '24 jam', '30d' => '30 hari', '12m' => '12 bulan'] as $key => $label)
                        <button type="button" class="px-2.5 py-1" :class="range === '{{ $key }}' ? 'bg-zinc-800 text-white' : 'bg-white text-zinc-600 hover:bg-zinc-50'" @click="range = '{{ $key }}'; window.showHistory('{{ $key }}')">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            <div class="panel-body">
                <div class="h-56"><canvas id="historyChart" role="img" aria-label="Grafik riwayat suhu"></canvas></div>
                <p id="history-empty" class="hidden h-56 items-center justify-center text-sm text-zinc-500">Belum ada ringkasan per jam. Ringkasan dibuat setiap jam dari pembacaan perangkat.</p>
                <p class="mt-2 text-xs text-zinc-500">Rata-rata inlet dan outlet, serta suhu inlet tertinggi, per jam / hari / bulan ({{ $tz }}). Disimpan 1 tahun.</p>
            </div>
        </section>

        <div class="grid gap-4 xl:grid-cols-3">
            {{-- Event history --}}
            <section id="device-events" class="panel overflow-hidden xl:col-span-2">
                <div class="panel-head"><h2 class="panel-title">Riwayat event</h2><span class="font-mono text-[11px] text-zinc-500">20 terakhir · {{ $tz }}</span></div>
                @if ($recentEvents->isEmpty())
                    <p class="panel-body text-sm text-zinc-500">Belum ada event.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table-ops">
                            <thead><tr><th>Waktu</th><th>Event</th><th>Kondisi</th><th class="text-right">Inlet</th><th class="text-right">Outlet</th><th class="text-right">ΔT</th><th>Detail</th></tr></thead>
                            <tbody>
                                @foreach ($recentEvents as $event)
                                    <tr>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $event->received_at->inDisplayTz()->format('d/m H:i:s') }}</td>
                                        <td class="font-mono text-xs">{{ $event->event_type }}</td>
                                        <td><span class="status status-{{ strtolower($event->state) }}">{{ $event->state }}</span></td>
                                        <td class="text-right font-mono tabular-nums">{{ $temp($event->temperature_in) }}</td>
                                        <td class="text-right font-mono tabular-nums">{{ $temp($event->temperature_out) }}</td>
                                        <td class="text-right font-mono tabular-nums">{{ $temp($event->delta) }}</td>
                                        <td class="max-w-xs truncate text-xs text-zinc-600">{{ $event->details ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            <div class="space-y-4">
                {{-- Identity --}}
                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Informasi</h2>
                        @if ($canManage)<a href="{{ route('devices.edit', $device) }}" class="text-xs text-teal-700 hover:underline">Ubah</a>@endif
                    </div>
                    <dl class="divide-y divide-zinc-100 text-sm">
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Nama</dt><dd class="text-right text-zinc-900">{{ $device->name }}</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Jenis</dt><dd><span class="tag">{{ $device->device_type }}</span></dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Lokasi</dt><dd class="text-right text-zinc-900">{{ $device->location ?: '—' }}</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Terdaftar</dt><dd class="font-mono text-xs tabular-nums text-zinc-700">{{ $device->created_at?->inDisplayTz()->format('d/m/Y H:i') ?? '—' }}</dd></div>
                        @if ($device->description)
                            <div class="px-4 py-2"><dt class="text-zinc-500">Deskripsi</dt><dd class="mt-1 whitespace-pre-line text-zinc-700">{{ $device->description }}</dd></div>
                        @endif
                    </dl>
                </section>

                {{-- Detection rules for this device --}}
                @php
                    $defaults = app(\App\Services\Settings::class)->all();
                    $ruleFields = [
                        'temp_high' => ['Batas suhu inlet', '°C', '0.1'],
                        'delta_min' => ['ΔT minimum', '°C', '0.1'],
                        'confirm_seconds' => ['Konfirmasi ALARM', 'detik', '1'],
                        'clear_seconds' => ['Konfirmasi NORMAL', 'detik', '1'],
                        'online_timeout_seconds' => ['Batas offline', 'detik', '1'],
                    ];
                    $custom = $device->customRuleKeys();
                @endphp
                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Aturan deteksi</h2>
                        <span class="tag">{{ $custom ? count($custom).' khusus' : 'bawaan' }}</span>
                    </div>
                    @if ($canManage)
                        <form method="POST" action="{{ route('devices.rules.update', $device) }}" class="panel-body space-y-3">
                            @csrf
                            @method('PUT')
                            <p class="text-xs text-zinc-500">Kosongkan untuk memakai nilai bawaan dari <a href="{{ route('settings.edit') }}" class="text-teal-700 hover:underline">Pengaturan</a>.</p>
                            @foreach ($ruleFields as $key => [$label, $unit, $step])
                                <div class="flex items-center gap-3">
                                    <label for="rule_{{ $key }}" class="w-36 shrink-0 text-sm text-zinc-700">{{ $label }}</label>
                                    <div class="relative flex-1">
                                        <input id="rule_{{ $key }}" name="{{ $key }}" type="number" step="{{ $step }}" value="{{ old($key, $device->getAttribute('rule_'.$key)) }}" placeholder="{{ $defaults[$key] }} (bawaan)" class="field py-1 pr-12 font-mono tabular-nums">
                                        <span class="pointer-events-none absolute inset-y-0 right-2 flex items-center text-xs text-zinc-500">{{ $unit }}</span>
                                    </div>
                                </div>
                                @error($key)<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                            @endforeach
                            <div class="flex justify-end"><button type="submit" class="btn-primary">Simpan aturan</button></div>
                        </form>
                    @else
                        <dl class="divide-y divide-zinc-100 text-sm">
                            @foreach ($ruleFields as $key => [$label, $unit])
                                <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">{{ $label }}</dt><dd class="font-mono tabular-nums">{{ $device->rules()[$key] }} {{ $unit }}@if (in_array($key, $custom, true)) <span class="tag">khusus</span>@endif</dd></div>
                            @endforeach
                        </dl>
                    @endif
                </section>

                @if ($canManage)
                    {{-- Access --}}
                    <section class="panel">
                        <div class="panel-head"><h2 class="panel-title">Akses perangkat</h2></div>
                        <div class="panel-body space-y-3 text-sm">
                            <p class="text-zinc-600">Token hanya ditampilkan sekali saat dibuat. Buat token baru bila hilang; token lama langsung tidak berlaku.</p>
                            <div class="flex flex-wrap gap-2">
                                <form method="POST" action="{{ route('devices.credentials.regenerate', $device) }}" onsubmit="return confirm('Buat token baru? Token lama akan langsung tidak berlaku.');">@csrf<button type="submit" class="btn-secondary">Buat token baru</button></form>
                                <form method="POST" action="{{ route('devices.status.update', $device) }}">@csrf @method('PATCH')<input type="hidden" name="is_enabled" value="{{ $device->is_enabled ? '0' : '1' }}"><button type="submit" class="{{ $device->is_enabled ? 'btn-danger' : 'btn-primary' }}">{{ $device->is_enabled ? 'Nonaktifkan' : 'Aktifkan' }}</button></form>
                            </div>
                        </div>
                    </section>
                @endif
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
        (() => {
            const all = JSON.parse(document.getElementById('history-data').textContent);
            const canvas = document.getElementById('historyChart');
            const empty = document.getElementById('history-empty');
            const mono = { family: '"IBM Plex Mono", ui-monospace, monospace', size: 10 };
            let chart = null;

            window.showHistory = (range) => {
                const d = all[range];
                const has = d.labels.length > 0;
                canvas.parentElement.classList.toggle('hidden', !has);
                empty.classList.toggle('hidden', has);
                empty.classList.toggle('flex', !has);
                chart?.destroy();
                chart = null;
                if (!has || !window.Chart) return;
                chart = new Chart(canvas, {
                    type: 'line',
                    data: {
                        labels: d.labels,
                        datasets: [
                            { label: 'Inlet rata-rata', data: d.in_avg, borderColor: '#0f766e', backgroundColor: '#0f766e', borderWidth: 1.5, pointRadius: d.labels.length > 40 ? 0 : 2, tension: 0.2, spanGaps: true },
                            { label: 'Outlet rata-rata', data: d.out_avg, borderColor: '#71717a', backgroundColor: '#71717a', borderWidth: 1.5, pointRadius: d.labels.length > 40 ? 0 : 2, tension: 0.2, spanGaps: true },
                            { label: 'Inlet tertinggi', data: d.in_max, borderColor: '#dc2626', backgroundColor: '#dc2626', borderWidth: 1, borderDash: [4, 4], pointRadius: 0, tension: 0.2, spanGaps: true },
                        ],
                    },
                    options: {
                        animation: false,
                        maintainAspectRatio: false,
                        interaction: { intersect: false, mode: 'index' },
                        plugins: { legend: { position: 'top', align: 'end', labels: { color: '#52525b', boxWidth: 10, boxHeight: 2, font: mono } } },
                        scales: {
                            x: { ticks: { color: '#71717a', font: mono, maxTicksLimit: 12, maxRotation: 0 }, grid: { display: false }, border: { color: '#e4e4e7' } },
                            y: { ticks: { color: '#71717a', font: mono, callback: v => v + '°' }, grid: { color: '#f4f4f5' }, border: { display: false } },
                        },
                    },
                });
            };
            window.showHistory('24h');
        })();
    </script>
    @include('partials.live-refresh', ['ids' => ['device-monitoring', 'device-events']])
</x-app-layout>
