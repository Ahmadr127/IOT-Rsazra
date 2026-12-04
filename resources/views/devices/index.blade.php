<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Perangkat</h1>
    </x-slot>

    @php $canManage = Auth::user()->hasPermission('devices.manage'); $tz = now()->inDisplayTz()->format('T'); @endphp

    <div class="space-y-4">
        @if (session('status') === 'device-updated')
            <div class="notice-ok">Informasi perangkat berhasil diperbarui.</div>
        @elseif (session('status') === 'device-enabled')
            <div class="notice-ok">Perangkat diaktifkan.</div>
        @elseif (session('status') === 'device-disabled')
            <div class="notice-warn">Perangkat dinonaktifkan.</div>
        @endif

        <section class="panel overflow-hidden">
            <div class="panel-head">
                <h2 class="panel-title">{{ $devices->total() }} perangkat terdaftar</h2>
                @if ($canManage)<a href="{{ route('devices.create') }}" class="btn-primary">+ Daftarkan perangkat</a>@endif
            </div>
            <div class="overflow-x-auto">
                <table class="table-ops">
                    <thead>
                        <tr><th>ID</th><th>Nama</th><th>Jenis</th><th>Lokasi</th><th>Koneksi</th><th>Terakhir terlihat ({{ $tz }})</th><th>Terdaftar</th>@if ($canManage)<th class="text-right">Aksi</th>@endif</tr>
                    </thead>
                    <tbody>
                        @forelse ($devices as $device)
                            @php $online = $device->isOnline(); @endphp
                            <tr>
                                <td><a href="{{ route('devices.show', $device) }}" class="font-mono text-xs font-semibold text-zinc-900 hover:text-teal-700">{{ $device->identifier }}</a></td>
                                <td>{{ $device->name }}@if ($device->description)<p class="max-w-xs truncate text-xs text-zinc-500">{{ $device->description }}</p>@endif</td>
                                <td><span class="tag">{{ $device->device_type }}</span></td>
                                <td class="text-zinc-600">{{ $device->location ?: '—' }}@if ($device->customRuleKeys()) <span class="tag" title="Memakai aturan deteksi sendiri">aturan khusus</span>@endif</td>
                                <td><span class="status {{ ! $device->is_enabled ? 'status-disabled' : ($online ? 'status-online' : 'status-offline') }}">{{ ! $device->is_enabled ? 'NONAKTIF' : ($online ? 'ONLINE' : 'OFFLINE') }}</span></td>
                                <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $device->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</td>
                                <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-600">{{ $device->created_at?->inDisplayTz()->format('d/m/Y') ?? '—' }}</td>
                                @if ($canManage)
                                    <td class="whitespace-nowrap text-right text-xs">
                                        <a href="{{ route('devices.show', $device) }}" class="text-zinc-600 hover:text-zinc-900">Detail</a>
                                        <span class="mx-1 text-zinc-300">·</span>
                                        <a href="{{ route('devices.edit', $device) }}" class="text-teal-700 hover:underline">Ubah</a>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $canManage ? 8 : 7 }}" class="py-10 text-center text-sm text-zinc-500">Belum ada perangkat terdaftar.@if ($canManage) <a href="{{ route('devices.create') }}" class="text-teal-700 hover:underline">Daftarkan perangkat pertama</a>.@endif</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($devices->hasPages())<div class="border-t border-zinc-200 px-4 py-2">{{ $devices->links() }}</div>@endif
        </section>
    </div>
</x-app-layout>
