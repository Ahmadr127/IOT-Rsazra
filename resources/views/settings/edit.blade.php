<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Pengaturan sistem</h1>
    </x-slot>

    @php
        $v = fn (string $key) => old($key, $values[$key]);
        $savedSsid = (string) $values['new_device_wifi_ssid'];
        $hasPassword = $values['new_device_wifi_password'] !== '';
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
        @if (session('mqttWarning'))
            <div class="notice-err">{{ session('mqttWarning') }}</div>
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
                           placeholder="{{ $hasPassword ? 'Kosongkan bila tidak diganti' : '' }}">
                    <label class="mt-1 flex items-center gap-2 text-xs text-zinc-600"><input type="checkbox" name="new_device_wifi_open" value="1" class="rounded border-zinc-300"> Wi-Fi tanpa kata sandi</label>
                    @error('new_device_wifi_password')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2 rounded border border-zinc-200 bg-zinc-50 p-3 text-sm"
                     x-data="wifiReveal(@js(route('settings.wifi.reveal')))">
                    <p class="font-medium text-zinc-700">Tersimpan sekarang</p>
                    <dl class="mt-1 grid grid-cols-[auto_1fr] items-center gap-x-3 gap-y-1">
                        <dt class="text-zinc-500">Wi-Fi</dt>
                        <dd class="font-mono" data-testid="saved-ssid">{{ $savedSsid !== '' ? $savedSsid : '—' }}</dd>
                        <dt class="text-zinc-500">Kata sandi</dt>
                        <dd class="flex flex-wrap items-center gap-2">
                            @if (! $hasPassword)
                                <span class="text-zinc-500">{{ $savedSsid !== '' ? 'tanpa kata sandi' : '—' }}</span>
                            @else
                                <span class="font-mono" x-text="shown ? password : '••••••••'">••••••••</span>
                                @if (auth()->user()->hasPermission('users.manage'))
                                    <button type="button" class="btn-secondary px-2 py-0.5 text-xs" @click="toggle()" :disabled="loading"
                                            :aria-label="shown ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'">
                                        <svg x-show="!shown" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                                        <svg x-show="shown" x-cloak class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-6.5 0-10-7-10-7a18.5 18.5 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19M1 1l22 22"/></svg>
                                        <span x-text="shown ? 'Sembunyikan' : 'Tampilkan'">Tampilkan</span>
                                    </button>
                                    <button type="button" class="btn-secondary px-2 py-0.5 text-xs" @click="copy()" :disabled="loading">
                                        <span x-text="copied ? 'Tersalin' : 'Salin'">Salin</span>
                                    </button>
                                    <span x-show="error" x-cloak class="text-xs text-red-600" x-text="error"></span>
                                @else
                                    <span class="text-xs text-zinc-500">(hanya admin yang bisa melihat)</span>
                                @endif
                            @endif
                        </dd>
                        <dt class="text-zinc-500">Laptop server</dt>
                        <dd class="font-mono" data-testid="host-ssid">{{ $hostSsid ?? 'tidak diketahui' }}</dd>
                    </dl>
                    @if ($hostSsid !== null && $savedSsid !== '' && $hostSsid !== $savedSsid)
                        <div class="notice-warn mt-2">Laptop sekarang di Wi-Fi <strong>{{ $hostSsid }}</strong>, perangkat baru akan dipasang ke <strong>{{ $savedSsid }}</strong>. Pastikan perangkat bisa menjangkau server lewat Wi-Fi itu, atau ganti Nama Wi-Fi di atas lalu simpan.</div>
                    @endif
                </div>
                <p class="hint sm:col-span-2">Dikirim ke papan lewat kabel USB saat "Pasang via USB", bersama alamat server di atas. Kata sandi disimpan terenkripsi; admin bisa melihatnya dengan tombol Tampilkan. Kosongkan kolom kata sandi bila tidak diganti.</p>
            </div>
        </section>

        <section class="panel" id="sims-settings">
            <div class="panel-head"><h2 class="panel-title">Integrasi SIMS</h2></div>
            <div class="panel-body grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <label class="flex items-center gap-2 text-sm text-zinc-700 sm:col-span-2 lg:col-span-3">
                    <input type="hidden" name="sims_enabled" value="0">
                    <input type="checkbox" name="sims_enabled" value="1" class="rounded border-zinc-300" @checked(old('sims_enabled', $values['sims_enabled']))>
                    Kirim data sensor ke SIMS
                </label>
                <div class="sm:col-span-2 lg:col-span-3">
                    <label for="sims_base_url" class="label">Alamat SIMS</label>
                    <input id="sims_base_url" name="sims_base_url" type="url" maxlength="120" value="{{ old('sims_base_url', $values['sims_base_url']) }}" class="field mt-1 font-mono" placeholder="http://192.168.1.10:8000">
                    <p class="hint">Alamat yang dibuka papan sendiri (bukan laptop ini), tanpa <code class="font-mono">/api</code>. Papan memanggil <code class="font-mono">/api/login</code> dan <code class="font-mono">/api/data-suhu</code>.</p>
                    @error('sims_base_url')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sims_time_pagi" class="label">Jam kirim pagi (WIB)</label>
                    <input id="sims_time_pagi" name="sims_time_pagi" type="time" value="{{ old('sims_time_pagi', $values['sims_time_pagi']) }}" class="field mt-1 font-mono">
                    @error('sims_time_pagi')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sims_time_sore" class="label">Jam kirim sore (WIB)</label>
                    <input id="sims_time_sore" name="sims_time_sore" type="time" value="{{ old('sims_time_sore', $values['sims_time_sore']) }}" class="field mt-1 font-mono">
                    @error('sims_time_sore')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <p class="hint sm:col-span-2 lg:col-span-3">Akun SIMS dan pemetaan sensor diatur per perangkat (daftar <a href="#sims-devices" class="text-azra-500 hover:underline">Perangkat di SIMS</a> di bawah, atau halaman perangkat). Papan mengirim nilai sensor terakhir pada jam di atas sebagai slot "pagi" dan "sore"; gagal = dicoba lagi beberapa kali sampai 2 jam setelahnya. Perubahan dikirim ke papan otomatis.</p>
            </div>
        </section>

        <div class="flex justify-end">
            <button type="submit" class="btn-primary">Simpan pengaturan</button>
        </div>
    </form>

    {{-- Outside the settings form: each row posts its own "Kirim tes" form. Live-refreshed. --}}
    @php $sims = app(\App\Services\SimsIntegration::class); @endphp
    <section class="panel mt-4 max-w-4xl scroll-mt-4" id="sims-devices">
        <div class="panel-head">
            <h2 class="panel-title">Perangkat di SIMS</h2>
            @if ($simsDevices->whereNotNull('sims_username')->isNotEmpty())
                <form method="POST" action="{{ route('settings.sims.test-all') }}" onsubmit="return confirm('Kirim tes ke SIMS dari semua perangkat yang tersambung? Setiap papan mengirim nilai sensor sekarang ke slot pagi/sore hari ini di SIMS (jadwal tetap berjalan seperti biasa).');">@csrf<button type="submit" class="btn-secondary">Tes semua</button></form>
            @endif
        </div>
        @if (session('status') === 'sims-test-sent')
            <div class="notice-ok mx-4 mt-3">Permintaan tes dikirim ke {{ implode(', ', session('simsTested', [])) }}. Hasilnya muncul di kolom "Terakhir kirim" dalam beberapa detik.</div>
        @endif
        @if (session('simsWarning'))
            <div class="notice-err mx-4 mt-3">{{ session('simsWarning') }}</div>
        @endif
        @if ($simsDevices->isEmpty())
            <p class="panel-body text-sm text-zinc-500">Belum ada perangkat.</p>
        @else
            <div class="overflow-x-auto">
                <table class="table-ops">
                    <thead><tr><th>Perangkat</th><th>Status</th><th>Terakhir kirim</th><th>Terakhir berhasil</th><th class="col-actions">Aksi</th></tr></thead>
                    <tbody>
                        @foreach ($simsDevices as $device)
                            @php
                                $state = $sims->state($device);
                                $tone = match ($state['state']) { 'active' => 'text-emerald-700', 'none', 'off' => 'text-zinc-500', default => 'text-amber-700' };
                            @endphp
                            <tr data-testid="sims-row-{{ $device->identifier }}">
                                <td>
                                    <a href="{{ route('devices.show', $device) }}" class="font-medium text-zinc-900 hover:underline">{{ $device->name }}</a>
                                    <span class="block text-[0.6875rem] text-zinc-500"><x-device.connection-badge :device="$device" /></span>
                                </td>
                                <td class="max-w-xs text-xs {{ $tone }}">{{ $state['text'] }}</td>
                                <td class="text-xs text-zinc-700">@if (filled($device->sims_username))@include('devices._sims-last', ['device' => $device])@else — @endif</td>
                                <td class="whitespace-nowrap font-mono text-xs tabular-nums text-zinc-700">{{ $device->sims_last_success_at?->inDisplayTz()->format('d/m/Y H:i') ?? '—' }}</td>
                                <td class="col-actions">
                                    <div class="flex items-center justify-end gap-3">
                                        <a href="{{ route('devices.sims.edit', $device) }}" class="text-xs text-azra-500 hover:underline">{{ filled($device->sims_username) ? 'Ubah' : 'Atur' }}</a>
                                        @if (in_array($state['state'], ['active', 'clock', 'waiting'], true))
                                            <form method="POST" action="{{ route('devices.sims.test', $device) }}" onsubmit="return confirm('Kirim tes ke SIMS dari {{ addslashes($device->name) }}? Papan mengirim nilai sensor sekarang ke slot pagi/sore hari ini di SIMS.');">@csrf<input type="hidden" name="from" value="settings"><button type="submit" class="btn-secondary">Kirim tes</button></form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    @include('partials.live-refresh', ['ids' => ['sims-devices']])

    <script>
        function wifiReveal(url) {
            return {
                password: '', loaded: false, shown: false, loading: false, copied: false, error: '',
                async load() {
                    if (this.loaded) return true;
                    this.loading = true; this.error = '';
                    try {
                        const res = await fetch(url, {
                            method: 'POST',
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                            cache: 'no-store',
                        });
                        if (!res.ok) throw new Error(res.status);
                        this.password = (await res.json()).password;
                        this.loaded = true;
                    } catch (e) {
                        this.error = 'Gagal memuat kata sandi.';
                    } finally {
                        this.loading = false;
                    }
                    return this.loaded;
                },
                async toggle() {
                    if (this.shown) { this.shown = false; return; }
                    if (await this.load()) this.shown = true;
                },
                async copy() {
                    if (!(await this.load())) return;
                    try {
                        await navigator.clipboard.writeText(this.password);
                    } catch (e) {
                        // http on a LAN address: no Clipboard API, fall back to a hidden textarea.
                        const t = document.createElement('textarea');
                        t.value = this.password; t.style.position = 'fixed'; t.style.opacity = '0';
                        document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove();
                    }
                    this.copied = true; setTimeout(() => this.copied = false, 1500);
                },
            };
        }
    </script>
</x-app-layout>
