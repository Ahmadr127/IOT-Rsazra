<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Pengaturan sistem</h1>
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
            <div class="notice-ok">Pengaturan sistem tersimpan.</div>
        @endif

        <p class="text-sm text-zinc-600">Aturan deteksi (batas suhu, ΔT, waktu konfirmasi, batas offline) diatur per perangkat di halaman <a href="{{ route('devices.index') }}" class="text-azra-500 hover:underline">Perangkat</a>.</p>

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
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Wi-Fi untuk perangkat baru</h2></div>
            <div class="panel-body grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="new_device_wifi_ssid" class="label">Nama Wi-Fi (SSID)</label>
                    <input id="new_device_wifi_ssid" name="new_device_wifi_ssid" type="text" maxlength="32" value="{{ old('new_device_wifi_ssid', $values['new_device_wifi_ssid']) }}" class="field mt-1">
                    @error('new_device_wifi_ssid')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="new_device_wifi_password" class="label">Kata sandi Wi-Fi</label>
                    <input id="new_device_wifi_password" name="new_device_wifi_password" type="password" maxlength="63" autocomplete="new-password" class="field mt-1"
                           placeholder="{{ $values['new_device_wifi_password'] !== '' ? '•••••••• (tersimpan, kosongkan bila tidak diganti)' : '' }}">
                    <label class="mt-1 flex items-center gap-2 text-xs text-zinc-600"><input type="checkbox" name="new_device_wifi_open" value="1" class="rounded border-zinc-300"> Wi-Fi tanpa kata sandi</label>
                    @error('new_device_wifi_password')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <p class="hint sm:col-span-2">Dikirim ke papan lewat kabel USB saat "Pasang via USB", bersama alamat server di atas. Kata sandi disimpan terenkripsi dan tidak pernah ditampilkan lagi.</p>
            </div>
        </section>

        <div class="flex justify-end">
            <button type="submit" class="btn-primary">Simpan pengaturan</button>
        </div>
    </form>
</x-app-layout>
