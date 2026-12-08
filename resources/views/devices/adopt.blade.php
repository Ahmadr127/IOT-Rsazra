<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">Daftarkan papan {{ $pending->mac_address }}</h1></div>
    </x-slot>

    @if (session('mqttWarning'))
        <div class="notice-err mb-4">{{ session('mqttWarning') }}</div>
    @endif

    <form method="POST" action="{{ route('devices.adopt.store', $pending) }}" class="space-y-4"
          x-data="{ target: @js((string) old('target', 'new')) }">
        @csrf
        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Papan yang menunggu</h2></div>
            <dl class="grid gap-px bg-zinc-200 text-sm sm:grid-cols-4">
                <div class="bg-white px-4 py-2"><dt class="metric-label">MAC</dt><dd class="font-mono">{{ $pending->mac_address }}</dd></div>
                <div class="bg-white px-4 py-2"><dt class="metric-label">Kode</dt><dd class="font-mono font-semibold">{{ $pending->code }}</dd></div>
                <div class="bg-white px-4 py-2"><dt class="metric-label">Firmware</dt><dd class="font-mono">{{ $pending->firmware_version ?: '—' }}</dd></div>
                <div class="bg-white px-4 py-2"><dt class="metric-label">Sensor terdeteksi</dt><dd class="font-mono">{{ count($probes) }}</dd></div>
            </dl>
            <div class="panel-body space-y-3 text-sm">
                <div>
                    <p class="metric-label">Sensor terdeteksi di papan</p>
                    @forelse ($probes as $probe)
                        <p class="font-mono text-xs text-zinc-700">One-Wire · {{ $probe['rom'] }} · {{ $probe['t'] === null ? 'tidak terbaca' : number_format($probe['t'], 2).' °C' }}</p>
                    @empty
                        <p class="text-xs text-zinc-500">Belum ada sensor yang dilaporkan papan. Sensor analog dan digital tidak dilaporkan papan; atur pin-nya di bagian Sensor di bawah.</p>
                    @endforelse
                </div>
                <p class="text-zinc-600">Pastikan kode di atas sama dengan kode yang tercetak di serial monitor papan (<code class="font-mono">kode adopsi ...</code>), supaya yang didaftarkan benar papan Anda.</p>
                <div class="max-w-md space-y-2">
                    <x-input-label for="target" value="Daftarkan sebagai" />
                    <select id="target" name="target" x-model="target" class="field text-sm">
                        <option value="new">Perangkat baru</option>
                        @foreach ($existing as $d)
                            <option value="{{ $d->id }}">Gantikan papan {{ $d->name }} ({{ $d->identifier }})</option>
                        @endforeach
                    </select>
                    <p class="hint" x-show="target !== 'new'">Riwayat, aturan dan pengaturan sensor perangkat itu tetap; login lamanya diganti, jadi papan lama (bila masih menyala) tidak bisa masuk lagi. Bila sensor di papan ini berbeda, pilih ulang di halaman Ubah setelahnya.</p>
                    @if ($previous)<p class="notice-warn text-xs">Papan ini sebelumnya terhubung sebagai <b>{{ $previous->name }}</b> <span class="font-mono">({{ $previous->identifier }})</span>. Pilih "Gantikan papan {{ $previous->name }}" untuk menyambungkannya kembali.</p>@endif
                </div>
            </div>
        </section>

        <section class="panel" x-show="target === 'new'">
            <div class="panel-head"><h2 class="panel-title">Perangkat baru</h2></div>
            <fieldset class="panel-body" :disabled="target !== 'new'">@include('devices._form')</fieldset>
        </section>

        <div class="flex justify-end gap-2">
            <a href="{{ route('devices.index') }}" class="btn-secondary">Batal</a>
            <button type="submit" class="btn-primary">Daftarkan papan</button>
        </div>
    </form>
</x-app-layout>
