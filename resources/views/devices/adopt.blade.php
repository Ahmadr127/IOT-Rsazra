<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">Daftarkan papan baru</h1></div>
    </x-slot>

    @if (session('mqttWarning'))
        <div class="notice-err mb-4">{{ session('mqttWarning') }}</div>
    @endif
    @if ($previous)
        <p class="notice-warn mb-4 text-sm">Papan ini sebelumnya terhubung sebagai <b>{{ $previous->name }}</b>. Untuk menyambungkannya kembali (riwayat tetap), buka Pengaturan tambahan dan pilih "Gantikan papan {{ $previous->name }}".</p>
    @endif

    <form method="POST" action="{{ route('devices.register.store', $pending) }}" class="panel"
          x-data="{ target: @js((string) old('target', 'new')) }">
        @csrf
        <div class="panel-head"><h2 class="panel-title">Papan baru · kode <span class="font-mono">{{ $pending->code }}</span></h2>
            <span class="text-xs text-zinc-500">Beri nama, periksa sensornya, lalu Daftarkan.</span></div>
        <div class="panel-body">
            <p class="notice-warn mb-4 text-sm" x-show="target !== 'new'" x-cloak>Papan ini akan menggantikan papan perangkat yang dipilih di Pengaturan tambahan. Nama dan sensor perangkat itu tidak diubah di sini.</p>
            @include('devices._form', ['adopting' => true])
        </div>
        <div class="flex justify-end gap-2 border-t border-zinc-200 px-4 py-3">
            <a href="{{ route('devices.index') }}" class="btn-secondary">Batal</a>
            <button type="submit" class="btn-primary">Daftarkan</button>
        </div>
    </form>
</x-app-layout>
