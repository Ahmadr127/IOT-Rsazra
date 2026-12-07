<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm">
            <a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a>
            <span class="text-zinc-300">/</span>
            <h1 class="font-semibold text-zinc-900">{{ $device->name }}</h1>
            <span class="font-mono text-[0.6875rem] text-zinc-400">{{ $device->identifier }}</span>
        </div>
    </x-slot>

    @php
        $temp = fn (?float $t) => $t === null ? '—' : number_format($t, 2);
        $tz = now()->inDisplayTz()->format('T');
        $canManage = Auth::user()->hasPermission('devices.manage');
    @endphp

    <div class="space-y-4">
        @if (session('status') === 'device-adopted')
            <div class="notice-ok">Papan berhasil diadopsi. Papan menerima login dan pengaturan sensornya, lalu tersambung sebagai perangkat ini dalam beberapa detik.</div>
        @elseif (session('status') === 'device-updated')
            <div class="notice-ok">Perangkat diperbarui. Pengaturan sensor baru dikirim ke papan bila berubah.</div>
        @elseif (session('status') === 'device-released')
            <div class="notice-warn">Perangkat dilepas. Papan menghapus loginnya dan kembali ke "Perangkat baru menunggu" (bila sedang mati: saat menyala lagi). Riwayat tetap tersimpan.</div>
        @elseif (session('status') === 'device-enabled')
            <div class="notice-ok">Perangkat diaktifkan.</div>
        @elseif (session('status') === 'device-disabled')
            <div class="notice-warn">Perangkat dinonaktifkan. Perangkat tidak dapat mengirim data.</div>
        @endif
        @if (session('mqttWarning'))
            <div class="notice-err">{{ session('mqttWarning') }}</div>
        @endif

        @if ($device->release_pending)
            <div class="notice-warn">Perangkat ini sudah dilepas dan menunggu papan kembali ke mode adopsi. Data dari papan diabaikan.</div>
        @elseif ($device->isAdopted() && $device->applied_config_version !== null && $device->applied_config_version !== $device->config_version)
            <div class="notice-warn">Papan belum memakai pengaturan sensor terbaru (versi {{ $device->config_version }}, papan versi {{ $device->applied_config_version }}). Pengaturan dikirim ulang otomatis saat papan tersambung.</div>
        @endif

        {{-- Live status strip --}}
        <section id="device-monitoring" class="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-zinc-200 bg-zinc-200 sm:grid-cols-3 lg:grid-cols-6">
            <div class="bg-white px-4 py-3"><p class="metric-label">Koneksi</p><p class="mt-1.5"><x-device.connection-badge :device="$device" live /></p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Kondisi</p><p class="mt-1.5">@if ($current)<x-device.state-badge :state="$current['state']" :identifier="$device->identifier" />@else<span class="text-sm text-zinc-400">—</span>@endif</p></div>
            @if ($device->isAcTemperature())
                <div class="bg-white px-4 py-3"><p class="metric-label">Inlet</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="temperature_in" data-format="2">{{ $temp($current['temperature_in'] ?? null) }}</span><span class="metric-unit">°C</span></p></div>
                <div class="bg-white px-4 py-3"><p class="metric-label">Outlet</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="temperature_out" data-format="2">{{ $temp($current['temperature_out'] ?? null) }}</span><span class="metric-unit">°C</span></p></div>
                <div class="bg-white px-4 py-3"><p class="metric-label">ΔT</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="delta" data-format="2">{{ $temp($current['delta'] ?? null) }}</span><span class="metric-unit">°C</span></p></div>
            @else
                @foreach ($device->channels->take(3) as $channel)
                    <div class="bg-white px-4 py-3"><p class="metric-label">{{ $channel->label }}</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="ch_{{ $channel->key }}" {!! $channel->liveFormatAttributes() !!}>{{ $channel->formatValue($channel->live_value) }}</span><span class="metric-unit">{{ $channel->displayUnit() }}</span></p></div>
                @endforeach
                @for ($i = $device->channels->count(); $i < 3; $i++)<div class="bg-white px-4 py-3"></div>@endfor
            @endif
            <div class="bg-white px-4 py-3"><p class="metric-label">Terakhir terlihat</p><p class="mt-1 font-mono text-sm tabular-nums text-zinc-700"><span data-live="{{ $device->identifier }}" data-field="at" data-format="datetime">{{ $device->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</span></p><p class="font-mono text-[0.625rem] text-zinc-400">{{ $tz }}</p></div>
        </section>

        @if (! $device->isAcTemperature() && $device->channels->count() > 3)
            <section class="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-zinc-200 bg-zinc-200 sm:grid-cols-4">
                @foreach ($device->channels->slice(3) as $channel)
                    <div class="bg-white px-4 py-3"><p class="metric-label">{{ $channel->label }}</p><p class="metric-value"><span data-live="{{ $device->identifier }}" data-field="ch_{{ $channel->key }}" {!! $channel->liveFormatAttributes() !!}>{{ $channel->formatValue($channel->live_value) }}</span><span class="metric-unit">{{ $channel->displayUnit() }}</span></p></div>
                @endforeach
            </section>
        @endif

        {{-- Long-term history from hourly summaries --}}
        <section class="panel" x-data="{ range: '24h' }">
            <script type="application/json" id="history-data">@json($history)</script>
            <div class="panel-head">
                <h2 class="panel-title">{{ $device->isAcTemperature() ? 'Riwayat suhu' : 'Riwayat pembacaan' }}</h2>
                <div class="flex overflow-hidden rounded border border-zinc-300 text-xs">
                    @foreach (['24h' => '24 jam', '30d' => '30 hari', '12m' => '12 bulan'] as $key => $label)
                        <button type="button" class="px-2.5 py-1" :class="range === '{{ $key }}' ? 'bg-azra-500 text-white' : 'bg-white text-zinc-600 hover:bg-azra-50'" @click="range = '{{ $key }}'; window.showHistory('{{ $key }}')">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            <div class="panel-body">
                <div class="h-56"><canvas id="historyChart" role="img" aria-label="Grafik riwayat suhu"></canvas></div>
                <p id="history-empty" class="hidden h-56 items-center justify-center text-sm text-zinc-500">Belum ada ringkasan per jam. Ringkasan dibuat setiap jam dari pembacaan perangkat.</p>
                <p class="mt-2 text-xs text-zinc-500">{{ $device->isAcTemperature() ? 'Rata-rata inlet dan outlet, serta suhu inlet tertinggi' : 'Rata-rata dan nilai tertinggi setiap sensor' }}, per jam / hari / bulan ({{ $tz }}). Disimpan 1 tahun.</p>
            </div>
        </section>

        <div class="grid gap-4 xl:grid-cols-3">
            {{-- Event history --}}
            <section id="device-events" class="panel overflow-hidden xl:col-span-2">
                <div class="panel-head"><h2 class="panel-title">Riwayat event</h2><span class="font-mono text-[0.6875rem] text-zinc-500">20 terakhir · {{ $tz }}</span></div>
                @if ($recentEvents->isEmpty())
                    <p class="panel-body text-sm text-zinc-500">Belum ada event.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table-ops">
                            <thead><tr><th>Waktu</th><th>Event</th><th>Kondisi</th>@if ($device->isAcTemperature())<th class="text-right">Inlet</th><th class="text-right">Outlet</th><th class="text-right">ΔT</th>@else<th>Nilai</th>@endif<th>Detail</th></tr></thead>
                            <tbody>
                                @foreach ($recentEvents as $event)
                                    <tr>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $event->received_at->inDisplayTz()->format('d/m H:i:s') }}</td>
                                        <td class="font-mono text-xs">{{ $event->event_type }}</td>
                                        <td><x-device.state-badge :state="$event->state" /></td>
                                        @if ($device->isAcTemperature())
                                            <td class="text-right font-mono tabular-nums">{{ $temp($event->temperature_in) }}</td>
                                            <td class="text-right font-mono tabular-nums">{{ $temp($event->temperature_out) }}</td>
                                            <td class="text-right font-mono tabular-nums">{{ $temp($event->delta) }}</td>
                                        @else
                                            <td class="whitespace-nowrap font-mono text-xs tabular-nums">
                                                @foreach ($device->channels as $channel)
                                                    <span class="block">{{ $channel->label }} {{ $channel->formatValue($event->values[$channel->key] ?? null) }} {{ $channel->displayUnit() }}</span>
                                                @endforeach
                                            </td>
                                        @endif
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
                        @if ($canManage)<a href="{{ route('devices.edit', $device) }}" class="text-xs text-azra-500 hover:underline">Ubah</a>@endif
                    </div>
                    <dl class="divide-y divide-zinc-100 text-sm">
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">ID perangkat</dt><dd class="font-mono text-xs text-zinc-700" title="Dibuat otomatis; dipakai sebagai login MQTT dan nama topik">{{ $device->identifier }}</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Jenis sensor</dt><dd class="text-right"><span class="tag">{{ $device->sensorSummary() }}</span></dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Lokasi</dt><dd class="text-right text-zinc-900">{{ $device->location ?: '—' }}</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">MAC</dt><dd class="font-mono text-xs text-zinc-700">{{ $device->mac_address ?: '—' }}</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Firmware</dt><dd class="font-mono text-xs text-zinc-700">{{ $device->firmware_version ?: '—' }}</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Pengaturan sensor</dt><dd class="font-mono text-xs text-zinc-700">versi {{ $device->config_version }}@if ($device->applied_config_version === $device->config_version) · dipakai papan @elseif ($device->applied_config_version !== null) · papan versi {{ $device->applied_config_version }} @endif</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Diadopsi</dt><dd class="font-mono text-xs tabular-nums text-zinc-700">{{ $device->adopted_at?->inDisplayTz()->format('d/m/Y H:i') ?? '—' }}</dd></div>
                        @if ($device->description)
                            <div class="px-4 py-2"><dt class="text-zinc-500">Deskripsi</dt><dd class="mt-1 whitespace-pre-line text-zinc-700">{{ $device->description }}</dd></div>
                        @endif
                    </dl>
                </section>

                {{-- Detection rules for this device --}}
                @php
                    $rules = $device->rules();
                    $ruleRows = ($device->isAcTemperature() ? [
                        'temp_high' => ['Batas suhu inlet', '°C'],
                        'delta_min' => ['ΔT minimum', '°C'],
                    ] : []) + [
                        'confirm_seconds' => ['Konfirmasi ALARM', 'detik'],
                        'clear_seconds' => ['Konfirmasi NORMAL', 'detik'],
                        'online_timeout_seconds' => ['Batas offline', 'detik'],
                    ];
                @endphp
                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Aturan deteksi</h2>
                        @if ($canManage)<a href="{{ route('devices.edit', $device) }}" class="text-xs text-azra-500 hover:underline">Ubah</a>@endif
                    </div>
                    <dl class="divide-y divide-zinc-100 text-sm">
                        @unless ($device->isAcTemperature())
                            @foreach ($device->channels as $channel)
                                <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">{{ $channel->label }}{{ $channel->isDigital() ? '' : ' normal' }}</dt><dd class="text-right font-mono tabular-nums text-zinc-900">{{ $channel->ruleText() }}</dd></div>
                            @endforeach
                        @endunless
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Interval pembacaan</dt><dd class="font-mono tabular-nums text-zinc-900">{{ $device->reading_interval_ms / 1000 }} detik</dd></div>
                        @foreach ($ruleRows as $key => [$label, $unit])
                            <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">{{ $label }}</dt><dd class="font-mono tabular-nums text-zinc-900">{{ in_array($key, ['temp_high', 'delta_min'], true) ? number_format($rules[$key], 1) : $rules[$key] }} {{ $unit }}</dd></div>
                        @endforeach
                    </dl>
                </section>

                @if ($canManage)
                    {{-- Access --}}
                    <section class="panel">
                        <div class="panel-head"><h2 class="panel-title">Akses perangkat</h2></div>
                        <div class="panel-body space-y-3 text-sm">
                            <p class="text-zinc-600">Lepas perangkat untuk memindahkan papan ini ke tempat lain atau menggantinya. Papan menghapus loginnya dan kembali ke "Perangkat baru menunggu"; riwayat perangkat ini tetap tersimpan.</p>
                            <div class="flex flex-wrap gap-2">
                                @unless ($device->release_pending)
                                    <form method="POST" action="{{ route('devices.release', $device) }}" onsubmit="return confirm('Lepas papan dari perangkat {{ addslashes($device->name) }}? Papan berhenti mengirim data sampai diadopsi lagi.');">@csrf<button type="submit" class="btn-secondary">Lepas perangkat</button></form>
                                @endunless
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
                        datasets: d.datasets.map(ds => ({
                            label: ds.label, data: ds.data, borderColor: ds.color, backgroundColor: ds.color,
                            borderWidth: ds.dashed ? 1 : 1.5, borderDash: ds.dashed ? [4, 4] : [],
                            pointRadius: ds.dashed || d.labels.length > 40 ? 0 : 2, tension: 0.2, spanGaps: true,
                        })),
                    },
                    options: {
                        animation: false,
                        maintainAspectRatio: false,
                        interaction: { intersect: false, mode: 'index' },
                        plugins: { legend: { position: 'top', align: 'end', labels: { color: '#52525b', boxWidth: 10, boxHeight: 2, font: mono } } },
                        scales: {
                            x: { ticks: { color: '#71717a', font: mono, maxTicksLimit: 12, maxRotation: 0 }, grid: { display: false }, border: { color: '#e4e4e7' } },
                            y: { ticks: { color: '#71717a', font: mono, callback: v => v + (d.unit === '°C' ? '°' : ' ' + d.unit) }, grid: { color: '#f4f4f5' }, border: { display: false } },
                        },
                    },
                });
            };
            window.showHistory('24h');
        })();
    </script>
    @include('partials.live-refresh', ['ids' => ['device-monitoring', 'device-events'], 'only' => [$device->identifier]])
</x-app-layout>
