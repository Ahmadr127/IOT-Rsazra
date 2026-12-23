<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Perangkat</h1>
    </x-slot>

    @php
        $canManage = Auth::user()->hasPermission('devices.manage');
        $tz = now()->inDisplayTz()->format('T');
        $waiting = $pending->where('ignored', false);
        $ignored = $pending->where('ignored', true);
    @endphp

    <div class="space-y-4">
        @if (session('status') === 'device-updated')
            <div class="notice-ok">Informasi perangkat berhasil diperbarui.</div>
        @elseif (session('status') === 'device-enabled')
            <div class="notice-ok">Perangkat diaktifkan.</div>
        @elseif (session('status') === 'device-disabled')
            <div class="notice-warn">Perangkat dinonaktifkan.</div>
        @elseif (session('status') === 'pending-gone')
            <div class="notice-warn">Perangkat sudah tidak ada di daftar menunggu. Daftar di bawah sudah diperbarui.</div>
        @elseif (session('status') === 'device-deleted')
            <div class="notice-ok">Perangkat {{ session('deletedName') }} dihapus beserta riwayatnya. Papannya akan muncul lagi di "Perangkat baru menunggu" sebagai papan baru.</div>
        @endif
        @if (session('mqttWarning'))
            <div class="notice-err">{{ session('mqttWarning') }}</div>
        @endif

        @if ($canManage)
            {{-- Boards in the lobby, waiting to be adopted --}}
            <section id="pending-devices" class="panel overflow-hidden {{ $waiting->isNotEmpty() ? 'border-azra-500' : '' }}">
                <div class="panel-head {{ $waiting->isNotEmpty() ? 'bg-azra-50' : '' }}">
                    <h2 class="panel-title">Perangkat baru menunggu · {{ $waiting->count() }}</h2>
                    <span class="text-xs text-zinc-500">Papan baru muncul di sini setelah tersambung ke Wi-Fi dan server.</span>
                </div>
                @if ($waiting->isEmpty())
                    <p class="panel-body text-sm text-zinc-500">Tidak ada papan yang menunggu. Colok papan baru ke PC dengan agent USB lalu buka <a href="{{ route('usb.index') }}" class="text-azra-500 hover:underline">Pasang via USB</a>.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table-ops">
                            <thead><tr><th>MAC</th><th>Kode</th><th>Firmware</th><th>Sensor terdeteksi</th><th>Pertama terlihat ({{ $tz }})</th><th>Terakhir terlihat</th><th class="col-actions">Aksi</th></tr></thead>
                            <tbody>
                                @foreach ($waiting as $p)
                                    @php $previous = $p->previousDevice(); $active = $p->isActive(); $cancelled = $p->cancellation(); @endphp
                                    <tr class="{{ $active ? '' : 'text-zinc-400 opacity-60' }}">
                                        <td class="font-mono text-xs">{{ $p->mac_address }}@if ($previous)<span class="block text-[0.625rem] text-amber-700">sebelumnya {{ $previous->name }}</span>@endif
                                            @if ($cancelled)
                                                <span class="block max-w-xs whitespace-normal font-sans text-xs font-medium text-red-700" data-cancelled-registration>Pendaftaran dibatalkan: {{ $cancelled->reason }}</span>
                                                <span class="block font-sans text-[0.625rem] text-zinc-500">sebelumnya {{ $cancelled->device_name }}, {{ $cancelled->cancelled_at->inDisplayTz()->format('d/m H:i') }}</span>
                                            @endif
                                        </td>
                                        <td class="font-mono text-xs font-semibold">{{ $p->code }}</td>
                                        <td class="font-mono text-xs">{{ $p->firmware_version ?: '—' }}</td>
                                        <td class="text-xs text-zinc-600">{{ \App\Support\SensorDetection::fromHardware($p->hardware)->summary() ?: '—' }}</td>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $p->first_seen_at->inDisplayTz()->format('d/m H:i:s') }}</td>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $p->last_seen_at->inDisplayTz()->format('d/m H:i:s') }}@unless ($active)<span class="block font-sans text-[0.625rem] text-amber-700">tidak aktif</span>@endunless</td>
                                        <td class="col-actions">
                                            <form method="POST" action="{{ route('devices.pending.ignore', $p) }}" class="inline">@csrf @method('PATCH')<input type="hidden" name="ignored" value="1"><button type="submit" class="text-xs text-zinc-500 hover:text-zinc-900">Abaikan</button></form>
                                            @if ($active && in_array($p->id, $autoPending ?? [], true))
                                                <span class="ml-2 text-xs text-azra-700" data-auto-registering title="Pasang &amp; daftarkan sedang berjalan: papan ini didaftarkan otomatis begitu sensornya terdeteksi.">Sedang didaftarkan otomatis…</span>
                                            @elseif ($active)
                                                <a href="{{ route('devices.register.create', $p) }}" class="btn-primary ml-2">{{ $previous ? 'Sambungkan kembali' : 'Daftarkan' }}</a>
                                            @else
                                                <span class="ml-2 text-xs text-zinc-500" title="Papan ini tidak mengirim kabar lebih dari {{ \App\Models\PendingDevice::ACTIVE_SECONDS }} detik: mati, dicabut, atau sudah dipasang ulang dengan kode baru.">Tidak aktif</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if ($ignored->isNotEmpty())
                    <details class="border-t border-zinc-200 px-4 py-2 text-xs text-zinc-500">
                        <summary class="cursor-pointer">{{ $ignored->count() }} papan diabaikan</summary>
                        <ul class="mt-2 space-y-1">
                            @foreach ($ignored as $p)
                                <li class="flex items-center gap-3"><span class="font-mono">{{ $p->mac_address }} · {{ $p->code }}</span>
                                    <form method="POST" action="{{ route('devices.pending.ignore', $p) }}">@csrf @method('PATCH')<input type="hidden" name="ignored" value="0"><button type="submit" class="text-azra-500 hover:underline">Tampilkan lagi</button></form></li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </section>
        @endif

        {{-- Search + filters. Outside #device-list so live refresh never swaps the
             inputs (typing keeps focus); the rows are filtered in the browser and
             the choice is kept in the URL (?q=&lokasi=&status=). --}}
        @if ($devices->isNotEmpty())
            <form id="device-filter" class="flex flex-wrap items-end gap-3" role="search" onsubmit="return false;">
                <label class="min-w-[14rem] flex-1">
                    <span class="text-xs font-medium text-zinc-600">Cari perangkat</span>
                    <input type="search" name="q" value="{{ request('q') }}" class="field mt-1" placeholder="Nama, lokasi, atau ID perangkat" autocomplete="off">
                </label>
                <label>
                    <span class="text-xs font-medium text-zinc-600">Lokasi</span>
                    <select name="lokasi" class="field mt-1 w-auto">
                        <option value="">Semua lokasi</option>
                        @foreach ($locations as $location)
                            <option value="{{ $location }}" @selected(request('lokasi') === $location)>{{ $location }}</option>
                        @endforeach
                    </select>
                </label>
                <label>
                    <span class="text-xs font-medium text-zinc-600">Status</span>
                    <select name="status" class="field mt-1 w-auto">
                        <option value="">Semua status</option>
                        @foreach (['NORMAL', 'ALARM', 'SENSOR_FAULT', 'OFFLINE'] as $status)
                            <option value="{{ $status }}" @selected(request('status') === $status)>{{ $status }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="button" class="btn-secondary" data-filter-reset hidden>Hapus filter</button>
            </form>
        @endif

        <section id="device-list" class="panel overflow-hidden">
            <div class="panel-head">
                <h2 class="panel-title">{{ $devices->count() }} perangkat terdaftar<span data-filter-count></span></h2>
            </div>
            <div class="overflow-x-auto">
                <table class="table-ops">
                    <thead>
                        <tr><th>Nama</th><th>Jenis sensor</th><th>Lokasi</th><th>Koneksi</th><th><x-device.condition-heading /></th><th>Terakhir terlihat ({{ $tz }})</th><th>Terdaftar</th>@if ($canManage)<th class="col-actions">Aksi</th>@endif</tr>
                    </thead>
                    <tbody>
                        @forelse ($devices as $device)
                            @php
                                // Status for the filter: OFFLINE when the device is not sending
                                // (offline, disabled, released, server down), otherwise its current
                                // condition. A state change makes live refresh re-render the row.
                                $condition = $device->currentCondition();
                                $filterStatus = (! $device->release_pending && $device->connectionState() === 'online')
                                    ? ($condition['state'] ?? '') : 'OFFLINE';
                            @endphp
                            <tr data-device-row
                                data-search="{{ \Illuminate\Support\Str::lower($device->name.' '.$device->location.' '.$device->identifier) }}"
                                data-location="{{ $device->location }}"
                                data-status="{{ $filterStatus }}">
                                <td><a href="{{ route('devices.show', $device) }}" class="font-semibold text-zinc-900 hover:text-azra-500">{{ $device->name }}</a><span class="ml-2 font-mono text-[0.625rem] text-zinc-400">{{ $device->identifier }}</span>@if ($device->onProbation())<span class="block text-xs text-amber-700" title="Bila dalam {{ \App\Services\RegistrationProbation::seconds() }} detik setelah papan tersambung tidak ada sensor yang terbaca stabil {{ \App\Services\RegistrationProbation::STEADY_SECONDS }} detik, pendaftaran dibatalkan otomatis.">Baru terdaftar · menunggu sensor terbaca stabil</span>@endif @if ($device->description)<p class="max-w-xs truncate text-xs text-zinc-500">{{ $device->description }}</p>@endif</td>
                                <td><span class="tag">{{ $device->sensorSummary() }}</span></td>
                                <td class="text-zinc-600">{{ $device->location ?: '—' }}</td>
                                <td>@if ($device->release_pending)<span class="status status-offline">DILEPAS</span>@else<x-device.connection-badge :device="$device" live />@endif</td>
                                <td><x-device.condition :device="$device" :condition="$condition" live /></td>
                                <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $device->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</td>
                                <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $device->adopted_at?->inDisplayTz()->format('d/m/Y') ?? '—' }}</td>
                                @if ($canManage)
                                    @php
                                        $deleteConfirm = "Hapus perangkat \"{$device->name}\" ({$device->identifier})?\n\n"
                                            ."Semua riwayat (pembacaan, event, grafik) ikut terhapus permanen dan tidak bisa dikembalikan. Login papan di broker juga dihapus.\n\n"
                                            ."Papan yang sedang online kembali ke \"Perangkat baru menunggu\" sebagai papan baru. Papan yang offline (firmware 2.4.1 ke atas) kembali sendiri beberapa menit setelah tersambung lagi; firmware lama: Pasang lewat USB atau tahan tombol BOOT 10 detik.";
                                    @endphp
                                    <td class="col-actions">
                                        <div class="inline-flex items-center justify-end gap-2 text-xs leading-5">
                                            <a href="{{ route('devices.show', $device) }}" class="leading-5 text-zinc-600 hover:text-zinc-900">Detail</a>
                                            <span class="leading-5 text-zinc-300" aria-hidden="true">·</span>
                                            <a href="{{ route('devices.edit', $device) }}" class="leading-5 text-azra-500 hover:underline">Ubah</a>
                                            <span class="leading-5 text-zinc-300" aria-hidden="true">·</span>
                                            <form method="POST" action="{{ route('devices.destroy', $device) }}" class="m-0 inline-flex"
                                                  onsubmit="return confirm(@js($deleteConfirm));">
                                                @csrf @method('DELETE')<button type="submit" class="m-0 border-0 bg-transparent p-0 text-xs leading-5 text-red-600 hover:underline">Hapus</button>
                                            </form>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canManage ? 8 : 7 }}" class="py-10 text-center text-sm text-zinc-500">Belum ada perangkat. Papan baru muncul di "Perangkat baru menunggu" untuk didaftarkan.</td></tr>
                        @endforelse
                        @if ($devices->isNotEmpty())
                            <tr data-filter-empty hidden><td colspan="{{ $canManage ? 8 : 7 }}" class="py-10 text-center text-sm text-zinc-500">Tidak ada perangkat yang cocok.</td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    @include('partials.live-refresh', ['ids' => ['pending-devices', 'device-list']])
    @include('partials.device-filter')
</x-app-layout>
