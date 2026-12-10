<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Jenis sensor</h1>
    </x-slot>

    <div class="space-y-4">
        @if (session('status') === 'type-created')
            <div class="notice-ok">Jenis sensor ditambahkan. Jenis ini sekarang bisa dipilih saat pendaftaran atau ubah perangkat.</div>
        @elseif (session('status') === 'type-updated')
            <div class="notice-ok">Jenis sensor diperbarui. Perubahan berlaku untuk sensor yang ditambahkan setelah ini.</div>
        @elseif (session('status') === 'type-deleted')
            <div class="notice-warn">Jenis sensor dihapus.</div>
        @endif
        @if (session('error'))
            <div class="notice-err">{{ session('error') }}</div>
        @endif

        <section class="panel overflow-hidden">
            <div class="panel-head">
                <h2 class="panel-title">{{ $types->count() }} jenis sensor</h2>
                <a href="{{ route('sensor-types.create') }}" class="btn-primary">+ Tambah jenis sensor</a>
            </div>
            <p class="border-b border-zinc-200 px-4 py-2 text-xs text-zinc-500">
                Jenis sensor dipilih per sensor saat pendaftaran atau ubah perangkat ("Sensor umum"). Nilai di sini adalah nilai awal; setiap perangkat masih bisa menyesuaikannya.
                Jenis yang masih dipakai sensor perangkat tidak bisa dihapus, supaya data dan riwayatnya tetap utuh; ganti jenis atau hapus sensornya dulu di halaman perangkat.
                Website hanya bisa memakai driver yang sudah ada di firmware. Sensor dengan chip/protokol sendiri (I2C seperti BME280/SHT31, UART seperti PZEM) butuh driver firmware baru.
            </p>
            <div class="overflow-x-auto">
                <table class="table-ops">
                    <thead><tr><th>Nama</th><th>Driver</th><th>Satuan</th><th>Nilai awal</th><th>Alarm awal</th><th>Tampilan</th><th class="text-right">Dipakai</th><th class="text-right">Aksi</th></tr></thead>
                    <tbody>
                        @forelse ($types as $type)
                            @php $s = $type->settings ?? []; @endphp
                            <tr>
                                <td><span class="font-medium text-zinc-900">{{ $type->name }}</span>@if ($type->description)<p class="max-w-sm truncate text-xs text-zinc-500">{{ $type->description }}</p>@endif</td>
                                <td><span class="tag whitespace-nowrap">{{ \App\Models\SensorType::DRIVERS[$type->driver] ?? $type->driver }}</span></td>
                                <td class="font-mono text-xs">{{ $type->unit ?: '—' }}</td>
                                <td class="font-mono text-xs text-zinc-600">
                                    @if ($type->driver === 'analog')
                                        {{ $s['v_min'] + 0 }}–{{ $s['v_max'] + 0 }} V → {{ $s['min'] + 0 }}–{{ $s['max'] + 0 }} {{ $type->unit }} · pembagi {{ $s['divider'] + 0 }}
                                    @elseif ($type->driver === 'dht')
                                        {{ \App\Models\SensorType::MEASURES[$s['measure'] ?? 'humidity'] ?? '—' }}
                                    @elseif ($type->driver === 'digital')
                                        {{ $s['on_label'] }} / {{ $s['off_label'] }} · aktif {{ $s['active_low'] ? 'LOW' : 'HIGH' }} · {{ \App\Models\SensorType::PULLS[$s['pull']] ?? $s['pull'] }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="font-mono text-xs text-zinc-600">
                                    @if ($type->driver === 'digital')
                                        {{ isset($s['alarm_when']) ? 'saat '.($s['alarm_when'] === 'on' ? $s['on_label'] : $s['off_label']) : '—' }}
                                    @else
                                        {{ $type->rule_min === null ? '—' : $type->rule_min + 0 }} – {{ $type->rule_max === null ? '—' : $type->rule_max + 0 }}
                                    @endif
                                </td>
                                <td class="text-xs text-zinc-700"><span class="whitespace-nowrap">{{ \App\Models\SensorType::DISPLAYS[$type->display] ?? $type->display }}</span>@if ($type->display === 'gauge' && ($type->range_min !== null || $type->range_max !== null))<span class="block font-mono text-[0.625rem] text-zinc-500">{{ $type->range_min === null ? 'otomatis' : $type->range_min + 0 }} – {{ $type->range_max === null ? 'otomatis' : $type->range_max + 0 }}</span>@endif</td>
                                <td class="whitespace-nowrap text-right text-xs">
                                    @if ($type->channels_count > 0)
                                        <span class="font-mono tabular-nums text-zinc-900">{{ $type->channels_count }} sensor</span>
                                        <p class="text-zinc-500">di {{ $type->devices_count }} perangkat</p>
                                    @else
                                        <span class="text-zinc-400">Belum dipakai</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap text-right text-xs">
                                    <a href="{{ route('sensor-types.edit', $type) }}" class="text-azra-500 hover:underline">Ubah</a>
                                    <span class="mx-1 text-zinc-300">·</span>
                                    @if ($type->channels_count === 0)
                                        <form method="POST" action="{{ route('sensor-types.destroy', $type) }}" class="inline" onsubmit="return confirm(@js('Hapus jenis sensor "'.$type->name.'"?'));">@csrf @method('DELETE')<button type="submit" class="text-red-600 hover:underline">Hapus</button></form>
                                    @else
                                        <button type="button" disabled class="cursor-not-allowed text-zinc-400" title="Tidak bisa dihapus: masih dipakai oleh {{ $type->channels_count }} sensor di {{ $type->devices_count }} perangkat. Ganti jenis atau hapus sensornya di halaman perangkat dulu.">Hapus</button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8"class="py-10 text-center text-sm text-zinc-500">Belum ada jenis sensor.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-app-layout>
