<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">Daftarkan papan baru</h1></div>
    </x-slot>

    @if (session('mqttWarning'))
        <div class="notice-err mb-4">{{ session('mqttWarning') }}</div>
    @endif
    @if ($previous)
        <p class="notice-warn mb-4 text-sm">Papan ini sudah punya perangkat: <b>{{ $previous->name }}</b> ({{ $previous->location ?: 'tanpa lokasi' }}).</p>
    @endif

    <form method="POST" action="{{ route('devices.register.store', $pending) }}" class="panel"
          x-data="{ target: @js((string) old('target', $previous?->id ?? 'new')) }">
        @csrf
        <div class="panel-head"><h2 class="panel-title">Papan baru · kode <span class="font-mono">{{ $pending->code }}</span></h2>
            <span class="text-xs text-zinc-500">Beri nama, periksa sensornya, lalu Daftarkan.</span></div>
        <div class="panel-body">
            @if ($previous)
                {{-- No name attributes: the "target" field of the form follows x-model. --}}
                <div class="mb-4 space-y-2 text-sm">
                    <label class="flex items-start gap-2"><input type="radio" value="{{ $previous->id }}" x-model="target" class="mt-0.5 border-zinc-300 text-azra-500 focus:ring-azra-500">
                        <span><span class="font-medium text-zinc-800">Sambungkan kembali ke {{ $previous->name }}</span><span class="block text-xs text-zinc-500">Nama, lokasi, riwayat, batas alarm dan SIMS tetap.</span></span></label>
                    <label class="flex items-start gap-2"><input type="radio" value="new" x-model="target" class="mt-0.5 border-zinc-300 text-azra-500 focus:ring-azra-500">
                        <span><span class="font-medium text-zinc-800">Daftarkan sebagai perangkat baru</span><span class="block text-xs text-zinc-500">Hanya bila papan dipindah ke tempat lain. {{ $previous->name }} tetap di daftar sebagai OFFLINE, dengan riwayatnya.</span></span></label>
                </div>
            @endif
            <p class="notice-warn mb-4 text-sm" x-show="target !== 'new' && target !== @js((string) ($previous?->id ?? ''))" x-cloak>Papan ini akan menggantikan papan perangkat yang dipilih di Pengaturan tambahan. Nama dan sensor perangkat itu tidak diubah di sini.</p>
            @include('devices._form', ['adopting' => true])
        </div>
        <div class="flex justify-end gap-2 border-t border-zinc-200 px-4 py-3">
            <a href="{{ route('devices.index') }}" class="btn-secondary">Batal</a>
            <button type="submit" class="btn-primary" x-text="target === @js((string) ($previous?->id ?? '')) ? 'Sambungkan kembali' : 'Daftarkan'">Daftarkan</button>
        </div>
    </form>
</x-app-layout>
