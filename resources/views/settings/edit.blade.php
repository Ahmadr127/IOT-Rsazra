<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Pengaturan</h1>
    </x-slot>

    @php
        $v = fn (string $key) => old($key, $values[$key]);
        $field = function (string $key, string $label, string $unit = '', string $hint = '', string $type = 'number', string $step = '1') use ($v, $errors) {
            return view('settings._field', compact('key', 'label', 'unit', 'hint', 'type', 'step') + ['value' => $v($key), 'errors' => $errors]);
        };
    @endphp

    <form method="POST" action="{{ route('settings.update') }}" class="max-w-4xl space-y-4">
        @csrf
        @method('PUT')

        @if (session('status') === 'settings-saved')
            <div class="notice-ok">Pengaturan tersimpan dan langsung dipakai untuk pembacaan berikutnya.</div>
        @endif
        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Deteksi kondisi AC · nilai bawaan</h2><span class="text-xs text-zinc-500">Dipakai semua perangkat, kecuali yang punya aturan sendiri di halaman perangkatnya</span></div>
            <div class="panel-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                {!! $field('temp_high', 'Batas suhu inlet', '°C', 'ALARM bila suhu inlet di atas nilai ini.', 'number', '0.1') !!}
                {!! $field('delta_min', 'ΔT minimum', '°C', 'ALARM bila inlet − outlet di bawah nilai ini (AC tidak mendinginkan).', 'number', '0.1') !!}
                {!! $field('confirm_seconds', 'Konfirmasi ALARM', 'detik', 'Kondisi abnormal harus bertahan selama ini sebelum ALARM.') !!}
                {!! $field('clear_seconds', 'Konfirmasi NORMAL', 'detik', 'Kondisi normal harus bertahan selama ini sebelum kembali NORMAL.') !!}
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Koneksi perangkat</h2></div>
            <div class="panel-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    <label for="broker_host" class="label">Alamat server (broker MQTT)</label>
                    <input id="broker_host" name="broker_host" type="text" value="{{ $v('broker_host') }}" class="field mt-1 font-mono" placeholder="{{ $suggestedHost }}">
                    <p class="hint">Alamat yang dipakai perangkat untuk terhubung. Nama <code class="font-mono">{{ $suggestedHost }}</code> tetap berlaku walau IP laptop berganti. Diisi ke perangkat saat pemasangan.</p>
                    @error('broker_host')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                {!! $field('broker_port', 'Port broker', '', 'Biasanya 1883.') !!}
                {!! $field('online_timeout_seconds', 'Batas offline', 'detik', 'Bawaan: perangkat dianggap offline bila tidak mengirim data selama ini.') !!}
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Tampilan</h2></div>
            <div class="panel-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <label for="display_timezone" class="label">Zona waktu</label>
                    <select id="display_timezone" name="display_timezone" class="field mt-1">
                        @foreach ($timezones as $tzKey => $tzLabel)
                            <option value="{{ $tzKey }}" @selected($v('display_timezone') === $tzKey)>{{ $tzLabel }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </section>

        <div class="flex justify-end">
            <button type="submit" class="btn-primary">Simpan pengaturan</button>
        </div>
    </form>
</x-app-layout>
