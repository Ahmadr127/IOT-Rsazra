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
        $tz = now()->inDisplayTz()->format('T');
        $canManage = Auth::user()->hasPermission('devices.manage');
        $canManageCharts = Auth::user()->hasPermission('charts.manage');
    @endphp

    <div class="space-y-4">
        @if (session('status') === 'device-adopted')
            <div class="notice-ok">Papan berhasil didaftarkan. Papan menerima login dan pengaturan sensornya, lalu tersambung sebagai perangkat ini dalam beberapa detik. Bila dalam {{ \App\Services\RegistrationProbation::seconds() }} detik setelah tersambung tidak ada satu pun sensor yang terbaca, pendaftaran dibatalkan otomatis dan papan kembali ke "Perangkat baru menunggu".</div>
        @elseif (session('status') === 'device-updated')
            <div class="notice-ok">Perangkat diperbarui. Pengaturan sensor baru dikirim ke papan bila berubah.</div>
        @elseif (session('status') === 'device-released')
            <div class="notice-warn">Perangkat dilepas. Papan menghapus loginnya dan kembali ke "Perangkat baru menunggu" (bila sedang mati: saat menyala lagi). Riwayat tetap tersimpan.</div>
        @elseif (session('status') === 'device-enabled')
            <div class="notice-ok">Perangkat diaktifkan.</div>
        @elseif (session('status') === 'device-disabled')
            <div class="notice-warn">Perangkat dinonaktifkan. Perangkat tidak dapat mengirim data.</div>
        @elseif (session('status') === 'sims-saved')
            <div class="notice-ok">Akun SIMS tersimpan dan dikirim ke papan.</div>
        @elseif (session('status') === 'sims-removed')
            <div class="notice-warn">Akun SIMS dihapus. Papan berhenti mengirim ke SIMS.</div>
        @elseif (session('status') === 'sims-test-sent')
            <div class="notice-ok">Permintaan tes dikirim ke papan. Hasilnya muncul di panel SIMS dalam beberapa detik.</div>
        @endif
        @if (session('mqttWarning'))
            <div class="notice-err">{{ session('mqttWarning') }}</div>
        @endif

        @if ($device->release_pending)
            <div class="notice-warn">Perangkat ini sudah dilepas dan menunggu papan kembali ke mode pendaftaran. Data dari papan diabaikan.</div>
        @elseif ($device->isAdopted() && $device->applied_config_version !== null && $device->applied_config_version !== $device->config_version)
            <div class="notice-warn">Papan belum memakai pengaturan sensor terbaru (versi {{ $device->config_version }}, papan versi {{ $device->applied_config_version }}). Pengaturan dikirim ulang otomatis saat papan tersambung.</div>
        @endif

        {{-- Live status strip --}}
        <section id="device-monitoring" class="grid grid-cols-1 gap-px overflow-hidden rounded-md border border-zinc-200 bg-zinc-200 sm:grid-cols-3">
            <div class="bg-white px-4 py-3"><p class="metric-label">Koneksi</p><p class="mt-1.5"><x-device.connection-badge :device="$device" live /></p>@if ($hint = $device->offlineHint())<p class="mt-1 text-[0.6875rem] leading-snug text-zinc-500">{{ $hint['text'] }}</p>@endif</div>
            <div class="bg-white px-4 py-3"><p class="metric-label"><x-device.condition-heading /></p><p class="mt-1.5"><x-device.condition :device="$device" :condition="$current" live /></p></div>
            <div class="bg-white px-4 py-3"><p class="metric-label">Terakhir terlihat</p><p class="mt-1 font-mono text-sm tabular-nums text-zinc-700"><span data-live="{{ $device->identifier }}" data-field="at" data-format="datetime">{{ $device->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</span></p><p class="font-mono text-[0.625rem] text-zinc-400">{{ $tz }}</p></div>
        </section>

        {{-- Sensor widgets, drawn by each sensor type's "Tampilan" --}}
        <section id="device-sensors" class="panel">
            <div class="panel-head"><h2 class="panel-title">Sensor</h2><span class="text-[0.6875rem] text-zinc-500">Tampilan diatur per jenis sensor</span></div>
            @if ($device->channels->isEmpty())
                <p class="panel-body text-sm text-zinc-500">Belum ada sensor.@if ($canManage) <a href="{{ route('devices.edit', $device) }}" class="text-azra-500 hover:underline">Atur sensor</a>.@endif</p>
            @else
                @php $online = $device->isOnline(); @endphp
                <div class="panel-body grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($device->channels as $channel)
                        <x-sensor.widget :device="$device" :channel="$channel" :online="$online" :history="$sensorHistory" />
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Long-term history from hourly summaries --}}
        <section class="panel" x-data="{ range: '24h' }">
            <script type="application/json" id="history-data">@json($history)</script>
            <script type="application/json" id="chart-settings-data">@json($device->chartSettings())</script>
            <div class="panel-head">
                <h2 class="panel-title">Riwayat pembacaan</h2>
                <div class="flex items-center gap-3">
                @if ($canManageCharts && $device->chartedChannels()->isNotEmpty())
                    <button type="button" class="btn-secondary px-2.5 py-1 text-xs" title="Atur warna, sensor yang tampil, garis batas ALARM, dan sumbu Y grafik ini" data-chart-settings="{{ json_encode($device->chartSettingsPayload()) }}" onclick="window.dispatchEvent(new CustomEvent('open-chart-settings', { detail: this }))">
                        <svg class="h-3.5 w-3.5 text-azra-500" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.84 1.804A1 1 0 0 1 8.82 1h2.36a1 1 0 0 1 .98.804l.331 1.652a6.993 6.993 0 0 1 1.929 1.115l1.598-.54a1 1 0 0 1 1.186.447l1.18 2.044a1 1 0 0 1-.205 1.251l-1.267 1.113a7.047 7.047 0 0 1 0 2.228l1.267 1.113a1 1 0 0 1 .206 1.25l-1.18 2.045a1 1 0 0 1-1.187.447l-1.598-.54a6.993 6.993 0 0 1-1.929 1.115l-.33 1.652a1 1 0 0 1-.98.804H8.82a1 1 0 0 1-.98-.804l-.331-1.652a6.993 6.993 0 0 1-1.929-1.115l-1.598.54a1 1 0 0 1-1.186-.447l-1.18-2.044a1 1 0 0 1 .205-1.251l1.267-1.114a7.05 7.05 0 0 1 0-2.227L1.821 7.773a1 1 0 0 1-.206-1.25l1.18-2.045a1 1 0 0 1 1.187-.447l1.598.54A6.992 6.992 0 0 1 7.51 3.456l.33-1.652ZM10 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" clip-rule="evenodd"/></svg>
                        Atur grafik
                    </button>
                @endif
                <div class="flex overflow-hidden rounded border border-zinc-300 text-xs">
                    @foreach (['24h' => '24 jam', '30d' => '30 hari', '12m' => '12 bulan'] as $key => $label)
                        <button type="button" class="px-2.5 py-1" :class="range === '{{ $key }}' ? 'bg-azra-500 text-white' : 'bg-white text-zinc-600 hover:bg-azra-50'" @click="range = '{{ $key }}'; window.showHistory('{{ $key }}')">{{ $label }}</button>
                    @endforeach
                </div>
                </div>
            </div>
            <div class="panel-body">
                <div class="h-56"><canvas id="historyChart" role="img" aria-label="Grafik riwayat pembacaan"></canvas></div>
                <p id="history-empty" class="hidden h-56 items-center justify-center text-sm text-zinc-500">Belum ada ringkasan per jam. Ringkasan dibuat setiap jam dari pembacaan perangkat.</p>
                <p class="mt-2 text-xs text-zinc-500">Rata-rata dan nilai tertinggi setiap sensor, per jam / hari / bulan ({{ $tz }}). Disimpan 1 tahun.</p>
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
                            <thead><tr><th>Waktu</th><th>Event</th><th>Kondisi ruangan</th><th>Nilai</th><th>Detail</th></tr></thead>
                            <tbody>
                                @foreach ($recentEvents as $event)
                                    <tr>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $event->received_at->inDisplayTz()->format('d/m H:i:s') }}</td>
                                        <td class="font-mono text-xs">{{ $event->event_type }}</td>
                                        <td><x-device.state-badge :state="$event->state" /></td>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums">
                                            @foreach ($device->channels as $channel)
                                                <span class="block">{{ $channel->label }} {{ $channel->formatValue($event->values[$channel->key] ?? null) }} {{ $channel->displayUnit() }}</span>
                                            @endforeach
                                        </td>
                                        <td class="max-w-xs text-xs text-zinc-600">
                                            <span class="block truncate">{{ $event->details ?: '—' }}</span>
                                            @if ($event->isAlarm())
                                                @if ($event->isAcknowledged())
                                                    <span class="block text-[0.6875rem] text-zinc-500">Ditangani {{ $event->acknowledged_by_name }} · {{ $event->acknowledged_at->inDisplayTz()->format('d/m H:i') }}</span>
                                                @elseif ($loop->first && $device->live_state === 'ALARM' && $device->isOnline())
                                                    <span class="block text-[0.6875rem] font-semibold text-red-600">Belum ditangani</span>
                                                @endif
                                            @endif
                                        </td>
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
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Sinyal WiFi</dt><dd class="text-right text-xs text-zinc-700">@if ($device->wifi_rssi !== null)<span class="font-mono tabular-nums">{{ $device->wifi_rssi }} dBm</span> · <span class="{{ $device->signalLabel() === 'lemah' ? 'font-semibold text-amber-600' : '' }}">{{ $device->signalLabel() }}</span>@if ($device->wifi_ssid)<span class="block text-[0.6875rem] text-zinc-400">{{ $device->wifi_ssid }}</span>@endif @else — @endif</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Putus terakhir</dt><dd class="text-right text-xs text-zinc-700">@if ($device->outage_cause)<span class="font-semibold">{{ $device->lastOutageLabel() }}</span><span class="block font-mono text-[0.6875rem] tabular-nums text-zinc-400">{{ $device->outage_started_at->inDisplayTz()->format('d/m H:i') }}–{{ $device->outage_ended_at->inDisplayTz()->format('H:i') }} · {{ $device->outage_started_at->diffForHumans($device->outage_ended_at, \Carbon\CarbonInterface::DIFF_ABSOLUTE, true) }}</span>@else — @endif</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Menyala sejak</dt><dd class="text-right text-xs text-zinc-700">@if ($device->booted_at)<span class="font-mono tabular-nums">{{ $device->booted_at->inDisplayTz()->format('d/m/Y H:i') }}</span><span class="block text-[0.6875rem] text-zinc-400">{{ \App\Models\Device::BOOT_REASONS[$device->boot_reason] ?? '—' }}</span>@else — @endif</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Firmware</dt><dd class="font-mono text-xs text-zinc-700">{{ $device->firmware_version ?: '—' }}</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Pengaturan sensor</dt><dd class="font-mono text-xs text-zinc-700">versi {{ $device->config_version }}@if ($device->applied_config_version === $device->config_version) · dipakai papan @elseif ($device->applied_config_version !== null) · papan versi {{ $device->applied_config_version }} @endif</dd></div>
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Terdaftar</dt><dd class="font-mono text-xs tabular-nums text-zinc-700">{{ $device->adopted_at?->inDisplayTz()->format('d/m/Y H:i') ?? '—' }}</dd></div>
                        @if ($device->description)
                            <div class="px-4 py-2"><dt class="text-zinc-500">Deskripsi</dt><dd class="mt-1 whitespace-pre-line text-zinc-700">{{ $device->description }}</dd></div>
                        @endif
                    </dl>
                </section>

                {{-- Detection rules for this device --}}
                @php
                    $rules = $device->rules();
                    $ruleRows = [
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
                        @foreach ($device->channels as $channel)
                            <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">{{ $channel->label }}{{ $channel->isDigital() ? '' : ' normal' }}</dt><dd class="text-right font-mono tabular-nums text-zinc-900">{{ $channel->ruleText() }}</dd></div>
                        @endforeach
                        <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Interval pembacaan</dt><dd class="font-mono tabular-nums text-zinc-900">{{ $device->reading_interval_ms / 1000 }} detik</dd></div>
                        @foreach ($ruleRows as $key => [$label, $unit])
                            <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">{{ $label }}</dt><dd class="font-mono tabular-nums text-zinc-900">{{ $rules[$key] }} {{ $unit }}</dd></div>
                        @endforeach
                    </dl>
                </section>


                {{-- SIMS: the board sends its readings to SIMS itself (App\Services\SimsIntegration). --}}
                @php
                    $simsState = app(\App\Services\SimsIntegration::class)->state($device);
                    $simsLast = $device->sims_board['last'] ?? null;
                    $simsTone = match ($simsState['state']) { 'active' => 'text-emerald-700', 'none', 'off' => 'text-zinc-500', default => 'text-amber-700' };
                @endphp
                <section id="device-sims" class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">SIMS</h2>
                        @if ($canManage)<a href="{{ route('devices.sims.edit', $device) }}" class="text-xs text-azra-500 hover:underline">{{ filled($device->sims_username) ? 'Ubah akun SIMS' : 'Atur akun SIMS' }}</a>@endif
                    </div>
                    <dl class="divide-y divide-zinc-100 text-sm">
                        <div class="px-4 py-2"><dt class="sr-only">Status</dt><dd class="text-xs {{ $simsTone }}" data-testid="sims-state">{{ $simsState['text'] }}</dd></div>
                        @if (filled($device->sims_username))
                            @if ($canManage)<div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Akun</dt><dd class="font-mono text-xs text-zinc-700">{{ $device->sims_username }}</dd></div>@endif
                            <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Tujuan</dt><dd class="text-right font-mono text-xs text-zinc-700">titik {{ $device->sims_titik_pantau_id ?? '—' }} · lokasi {{ $device->sims_lokasi_id ?? '—' }}</dd></div>
                            <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Sensor dikirim</dt><dd class="text-right text-xs text-zinc-700">
                                @forelse ($device->channels->whereNotNull('sims_parameter_id') as $channel)
                                    <span class="block">{{ $channel->label }} → <span class="font-mono">{{ $channel->sims_parameter_id }}</span></span>
                                @empty — @endforelse
                            </dd></div>
                            <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Terakhir kirim ke SIMS</dt><dd class="text-right text-xs text-zinc-700" data-testid="sims-last">
                                @if ($simsLast)
                                    <span class="font-semibold {{ $simsLast['ok'] ? 'text-emerald-700' : 'text-red-600' }}">{{ $simsLast['ok'] ? 'Berhasil' : 'Gagal' }}@if ($simsLast['code']) ({{ $simsLast['code'] }})@endif</span>@if ($simsLast['test']) <span class="tag">tes</span>@endif
                                    <span class="block font-mono text-[0.6875rem] tabular-nums text-zinc-500">{{ $simsLast['at'] ? \Illuminate\Support\Carbon::createFromTimestamp($simsLast['at'])->inDisplayTz()->format('d/m H:i') : (($device->sims_board['clock'] ?? false) ? 'tanpa jam' : 'jam papan belum tersinkron') }}@if ($simsLast['slot']) · slot {{ $simsLast['slot'] }}{{ $simsLast['date'] ? ' '.\Illuminate\Support\Carbon::parse($simsLast['date'])->format('d/m') : '' }}@endif @if ($simsLast['try'] > 1)· percobaan {{ $simsLast['try'] }}@endif</span>
                                    @if (! $simsLast['ok'] && $simsLast['msg'] !== '')<span class="block text-[0.6875rem] text-red-600">{{ $simsLast['msg'] }}</span>@endif
                                @else — @endif
                            </dd></div>
                            <div class="flex justify-between gap-4 px-4 py-2"><dt class="text-zinc-500">Terakhir berhasil</dt><dd class="font-mono text-xs tabular-nums text-zinc-700">{{ $device->sims_last_success_at?->inDisplayTz()->format('d/m/Y H:i') ?? '—' }}</dd></div>
                        @endif
                    </dl>
                    @if ($canManage && in_array($simsState['state'], ['active', 'clock', 'waiting'], true))
                        <div class="border-t border-zinc-200 px-4 py-3">
                            <form method="POST" action="{{ route('devices.sims.test', $device) }}" onsubmit="return confirm('Kirim tes ke SIMS? Papan mengirim nilai sensor sekarang ke slot pagi/sore hari ini di SIMS (jadwal tetap berjalan seperti biasa).');">@csrf<button type="submit" class="btn-secondary">Kirim tes ke SIMS</button></form>
                        </div>
                    @endif
                </section>

                @if ($canManage)
                    {{-- Access --}}
                    <section class="panel">
                        <div class="panel-head"><h2 class="panel-title">Akses perangkat</h2></div>
                        <div class="panel-body space-y-3 text-sm">
                            <p class="text-zinc-600">Lepas perangkat untuk memindahkan papan ini ke tempat lain atau menggantinya. Papan menghapus loginnya dan kembali ke "Perangkat baru menunggu"; riwayat perangkat ini tetap tersimpan.</p>
                            <div class="flex flex-wrap gap-2">
                                @unless ($device->release_pending)
                                    <form method="POST" action="{{ route('devices.release', $device) }}" onsubmit="return confirm('Lepas papan dari perangkat {{ addslashes($device->name) }}? Papan berhenti mengirim data sampai didaftarkan lagi.');">@csrf<button type="submit" class="btn-secondary">Lepas perangkat</button></form>
                                @endunless
                                <form method="POST" action="{{ route('devices.status.update', $device) }}"@if ($device->is_enabled) onsubmit="return confirm(@js("Nonaktifkan perangkat \"{$device->name}\"? Perangkat berhenti dipantau."));"@endif>@csrf @method('PATCH')<input type="hidden" name="is_enabled" value="{{ $device->is_enabled ? '0' : '1' }}"><button type="submit" class="{{ $device->is_enabled ? 'btn-danger' : 'btn-primary' }}">{{ $device->is_enabled ? 'Nonaktifkan' : 'Aktifkan' }}</button></form>
                            </div>
                        </div>
                    </section>
                @endif
            </div>
        </div>
    </div>
    <script type="module">
        (() => {
            const all = JSON.parse(document.getElementById('history-data').textContent);
            const canvas = document.getElementById('historyChart');
            const empty = document.getElementById('history-empty');
            const mono = { family: '"IBM Plex Mono", ui-monospace, monospace', size: 10 };
            let chart = null;
            let current = '24h';
            // "Atur grafik": colours, hidden sensors, limit lines, fixed Y axis.
            let settings = JSON.parse(document.getElementById('chart-settings-data').textContent);

            // Average and highest line per shown sensor in the sensor's colour,
            // then a red dashed line at each shown sensor's upper alarm limit.
            function datasetsFor(d) {
                const hidden = settings.hidden ?? [];
                const lines = d.datasets.filter(ds => !hidden.includes(ds.key)).map(ds => {
                    const color = settings.colors?.[ds.key] ?? '#007774';
                    return {
                        label: ds.label, data: ds.data, borderColor: color, backgroundColor: color,
                        borderWidth: ds.dashed ? 1 : 1.5, borderDash: ds.dashed ? [4, 4] : [],
                        pointRadius: ds.dashed || d.labels.length > 40 ? 0 : 2, tension: 0.2, spanGaps: true,
                    };
                });
                const limits = settings.show_limits === false ? [] : (all.limits ?? [])
                    .filter(l => l.max !== null && !hidden.includes(l.key))
                    .map(l => ({ label: 'Batas ' + l.label, data: d.labels.map(() => l.max), borderColor: '#dc2626', backgroundColor: '#dc2626', borderWidth: 1, borderDash: [4, 4], pointRadius: 0 }));
                return [...lines, ...limits];
            }

            document.addEventListener('chart-settings:saved', ({ detail }) => {
                if (detail.device !== @json($device->identifier)) return;
                settings = detail.settings;
                window.showHistory(current);
            });

            window.showHistory = (range) => {
                current = range;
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
                    data: { labels: d.labels, datasets: datasetsFor(d) },
                    options: {
                        animation: false,
                        maintainAspectRatio: false,
                        interaction: { intersect: false, mode: 'index' },
                        plugins: { legend: { position: 'top', align: 'end', labels: { color: '#52525b', boxWidth: 10, boxHeight: 2, font: mono } } },
                        scales: {
                            x: { ticks: { color: '#71717a', font: mono, maxTicksLimit: 12, maxRotation: 0 }, grid: { display: false }, border: { color: '#e4e4e7' } },
                            y: { ...(settings.y_mode === 'fixed' ? { min: settings.y_min, max: settings.y_max } : {}), ticks: { color: '#71717a', font: mono, callback: v => v + (d.unit === '°C' ? '°' : ' ' + d.unit) }, grid: { color: '#f4f4f5' }, border: { display: false } },
                        },
                    },
                });
            };
            window.showHistory('24h');
        })();
    </script>
    @include('partials.live-refresh', ['ids' => ['device-monitoring', 'device-sensors', 'device-events', 'device-sims'], 'only' => [$device->identifier]])
    @if ($canManageCharts)
        @include('partials.chart-settings-modal')
    @endif
</x-app-layout>
