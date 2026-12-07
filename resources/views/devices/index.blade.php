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
        @endif

        @if ($canManage)
            {{-- Boards in the lobby, waiting to be adopted --}}
            <section id="pending-devices" class="panel overflow-hidden {{ $waiting->isNotEmpty() ? 'border-azra-500' : '' }}">
                <div class="panel-head {{ $waiting->isNotEmpty() ? 'bg-azra-50' : '' }}">
                    <h2 class="panel-title">Perangkat baru menunggu · {{ $waiting->count() }}</h2>
                    <span class="text-xs text-zinc-500">Papan baru muncul di sini setelah tersambung ke Wi-Fi dan server.</span>
                </div>
                @if ($waiting->isEmpty())
                    <p class="panel-body text-sm text-zinc-500">Tidak ada papan yang menunggu. Flash firmware ke papan baru dan nyalakan; bila belum ada Wi-Fi, papan membuka Wi-Fi <code class="font-mono">AZRA-SETUP</code> untuk mengisi Wi-Fi dan alamat server.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table-ops">
                            <thead><tr><th>MAC</th><th>Kode</th><th>Firmware</th><th>Probe DS18B20</th><th>Pertama terlihat ({{ $tz }})</th><th>Terakhir terlihat</th><th class="text-right">Aksi</th></tr></thead>
                            <tbody>
                                @foreach ($waiting as $p)
                                    @php $previous = $p->previousDevice(); @endphp
                                    <tr>
                                        <td class="font-mono text-xs">{{ $p->mac_address }}@if ($previous)<span class="block text-[0.625rem] text-amber-700">sebelumnya {{ $previous->identifier }}</span>@endif</td>
                                        <td class="font-mono text-xs font-semibold">{{ $p->code }}</td>
                                        <td class="font-mono text-xs">{{ $p->firmware_version ?: '—' }}</td>
                                        <td class="font-mono text-xs text-zinc-600">
                                            @forelse ($p->probes() as $probe)
                                                <span class="block">{{ $probe['rom'] }} · {{ $probe['t'] === null ? 'tidak terbaca' : number_format($probe['t'], 2).' °C' }}</span>
                                            @empty
                                                —
                                            @endforelse
                                        </td>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $p->first_seen_at->inDisplayTz()->format('d/m H:i:s') }}</td>
                                        <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $p->last_seen_at->inDisplayTz()->format('d/m H:i:s') }}</td>
                                        <td class="whitespace-nowrap text-right">
                                            <form method="POST" action="{{ route('devices.pending.ignore', $p) }}" class="inline">@csrf @method('PATCH')<input type="hidden" name="ignored" value="1"><button type="submit" class="text-xs text-zinc-500 hover:text-zinc-900">Abaikan</button></form>
                                            <a href="{{ route('devices.adopt.create', $p) }}" class="btn-primary ml-2">Adopsi</a>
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

        <section class="panel overflow-hidden">
            <div class="panel-head">
                <h2 class="panel-title">{{ $devices->total() }} perangkat terdaftar</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="table-ops">
                    <thead>
                        <tr><th>ID</th><th>Nama</th><th>Jenis sensor</th><th>Lokasi</th><th>Koneksi</th><th>Terakhir terlihat ({{ $tz }})</th><th>Diadopsi</th>@if ($canManage)<th class="text-right">Aksi</th>@endif</tr>
                    </thead>
                    <tbody>
                        @forelse ($devices as $device)
                            <tr>
                                <td><a href="{{ route('devices.show', $device) }}" class="font-mono text-xs font-semibold text-zinc-900 hover:text-azra-500">{{ $device->identifier }}</a></td>
                                <td>{{ $device->name }}@if ($device->description)<p class="max-w-xs truncate text-xs text-zinc-500">{{ $device->description }}</p>@endif</td>
                                <td><span class="tag">{{ \App\Models\Device::PROFILES[$device->profile] ?? $device->profile }}</span></td>
                                <td class="text-zinc-600">{{ $device->location ?: '—' }}</td>
                                <td>@if ($device->release_pending)<span class="status status-offline">DILEPAS</span>@else<x-device.connection-badge :device="$device" />@endif</td>
                                <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $device->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</td>
                                <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $device->adopted_at?->inDisplayTz()->format('d/m/Y') ?? '—' }}</td>
                                @if ($canManage)
                                    <td class="whitespace-nowrap text-right text-xs">
                                        <a href="{{ route('devices.show', $device) }}" class="text-zinc-600 hover:text-zinc-900">Detail</a>
                                        <span class="mx-1 text-zinc-300">·</span>
                                        <a href="{{ route('devices.edit', $device) }}" class="text-azra-500 hover:underline">Ubah</a>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canManage ? 8 : 7 }}" class="py-10 text-center text-sm text-zinc-500">Belum ada perangkat. Papan baru muncul di "Perangkat baru menunggu" untuk diadopsi.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($devices->hasPages())<div class="border-t border-zinc-200 px-4 py-2">{{ $devices->links() }}</div>@endif
        </section>
    </div>
    @include('partials.live-refresh', ['ids' => ['pending-devices']])
</x-app-layout>
