{{-- Device form shared by "Adopsi" and "Ubah". Needs $device, $form
     (App\Support\DeviceSetup::formValues) and $probes (DS18B20 probes the
     board reported, each ['rom' => ..., 't' => ...]). --}}
@php
    $old = fn (string $key) => old($key, $form[$key] ?? null);
    $channels = old('channels', $form['channels']);
    // Probes the board reported, plus addresses already saved but not seen now.
    $probeList = collect($probes)->keyBy('rom');
    foreach (['inlet_rom', 'outlet_rom'] as $k) {
        if ($form[$k] && ! $probeList->has($form[$k])) {
            $probeList[$form[$k]] = ['rom' => $form[$k], 't' => null, 'missing' => true];
        }
    }
    $probeLabel = fn ($p) => $p['rom'].(isset($p['missing']) ? ' · tidak terdeteksi' : ($p['t'] === null ? ' · tidak terbaca' : ' · '.number_format($p['t'], 2).' °C'));
    $field = 'field mt-1 font-mono tabular-nums';
@endphp
<div class="grid gap-x-8 gap-y-6 lg:grid-cols-2"
     x-data="{ profile: @js($old('profile')), channels: @js(array_values($channels)), defaults: @js(\App\Support\DeviceSetup::ANALOG_DEFAULTS), max: {{ \App\Support\DeviceSetup::MAX_ANALOG_CHANNELS }} }">
    <section class="space-y-4">
        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Identitas dan lokasi</p>
            <p class="hint">Nama dan penempatan perangkat.</p>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="identifier" value="ID perangkat" />
                @if ($device->exists)
                    {{-- The identifier is the device's MQTT login and topic name, so it cannot change. --}}
                    <x-text-input id="identifier" type="text" class="mt-1 bg-zinc-50 font-mono text-zinc-600" :value="$device->identifier" disabled />
                    <p class="hint">Tidak dapat diubah: ID dipakai sebagai login MQTT dan nama topik perangkat.</p>
                @else
                    <x-text-input id="identifier" name="identifier" type="text" class="mt-1 font-mono" :value="old('identifier')" required maxlength="100" placeholder="AC-SERVER-02" />
                    <p class="hint">Unik. Huruf, angka, tanda hubung (-) atau garis bawah (_). Tidak dapat diubah setelah disimpan.</p>
                @endif
                <x-input-error :messages="$errors->get('identifier')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="name" value="Nama perangkat" />
                <x-text-input id="name" name="name" type="text" class="mt-1" :value="old('name', $device->name)" required maxlength="150" placeholder="Pemantau Suhu Ruang Server" />
                <x-input-error :messages="$errors->get('name')" class="mt-1" />
            </div>
            <div class="sm:col-span-2">
                <x-input-label for="location" value="Lokasi" />
                <x-text-input id="location" name="location" type="text" class="mt-1" :value="old('location', $device->location)" maxlength="150" placeholder="Ruang server" />
                <x-input-error :messages="$errors->get('location')" class="mt-1" />
            </div>
            <div class="sm:col-span-2">
                <x-input-label for="description" value="Deskripsi" />
                <textarea id="description" name="description" rows="2" maxlength="2000" class="field mt-1">{{ old('description', $device->description) }}</textarea>
                <x-input-error :messages="$errors->get('description')" class="mt-1" />
            </div>
            <div class="sm:col-span-2">
                <label class="inline-flex items-start gap-2">
                    <input type="checkbox" name="is_enabled" value="1" @checked(old('is_enabled', $device->exists ? $device->is_enabled : true)) class="mt-0.5 rounded-sm border-zinc-300 text-azra-500 focus:ring-azra-500">
                    <span class="text-sm"><span class="font-medium text-zinc-800">Aktif</span><span class="block text-xs text-zinc-500">Perangkat nonaktif tidak dapat mengirim data.</span></span>
                </label>
            </div>
        </div>

        <div class="pt-2">
            <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Jenis sensor</p>
            <p class="hint">Firmware yang sama membaca jenis sensor yang dipilih di sini.</p>
        </div>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach (\App\Models\Device::PROFILES as $value => $label)
                <label class="flex cursor-pointer items-start gap-2 rounded border border-zinc-200 px-3 py-2" :class="profile === '{{ $value }}' ? 'border-azra-500 bg-azra-50' : ''">
                    <input type="radio" name="profile" value="{{ $value }}" x-model="profile" class="mt-0.5 border-zinc-300 text-azra-500 focus:ring-azra-500">
                    <span class="text-sm"><span class="font-medium text-zinc-800">{{ $label }}</span>
                        <span class="block text-xs text-zinc-500">{{ $value === 'ac_temperature' ? 'Dua probe DS18B20: udara masuk dan keluar AC.' : 'Transduser tekanan analog 0.5–4.5 V, 1–'.\App\Support\DeviceSetup::MAX_ANALOG_CHANNELS.' sensor.' }}</span></span>
                </label>
            @endforeach
        </div>
        <x-input-error :messages="$errors->get('profile')" class="mt-1" />

        {{-- AC temperature: pick the probes --}}
        <div x-show="profile === 'ac_temperature'" class="space-y-4">
            @if ($probeList->isEmpty())
                <p class="notice-warn text-xs">Belum ada probe DS18B20 yang dilaporkan papan ini. Pasang probe, tunggu ±30 detik, lalu muat ulang halaman. Probe juga bisa dipilih nanti.</p>
            @else
                <p class="hint">Tidak yakin probe mana? Panaskan satu probe (genggam atau dekatkan korek), muat ulang halaman, lalu lihat suhu mana yang naik.</p>
            @endif
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['inlet_rom' => 'Probe INLET (udara masuk)', 'outlet_rom' => 'Probe OUTLET (udara keluar)'] as $key => $label)
                    <div>
                        <x-input-label :for="$key" :value="$label" />
                        <select id="{{ $key }}" name="{{ $key }}" class="field mt-1 font-mono text-xs" :disabled="profile !== 'ac_temperature'">
                            <option value="">— belum dipilih —</option>
                            @foreach ($probeList as $p)
                                <option value="{{ $p['rom'] }}" @selected($old($key) === $p['rom'])>{{ $probeLabel($p) }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get($key)" class="mt-1" />
                    </div>
                @endforeach
                <div>
                    <x-input-label for="onewire_pin" value="Pin data DS18B20" />
                    <select id="onewire_pin" name="onewire_pin" class="field mt-1 font-mono" :disabled="profile !== 'ac_temperature'">
                        @foreach (\App\Support\DeviceSetup::ONEWIRE_PINS as $pin)
                            <option value="{{ $pin }}" @selected((int) $old('onewire_pin') === $pin)>GPIO{{ $pin }}</option>
                        @endforeach
                    </select>
                    <p class="hint">Bawaan GPIO4.</p>
                </div>
            </div>
        </div>

        {{-- Pressure: analog channels --}}
        <div x-show="profile === 'pressure'" class="space-y-3">
            <p class="hint">Keluaran transduser 0.5–4.5 V harus diturunkan dengan pembagi tegangan (misalnya 10 kΩ / 20 kΩ = faktor 1.5), karena ADC ESP32 hanya membaca sampai ±3.1 V. Hanya GPIO32–39 (ADC1) yang bisa dibaca saat Wi-Fi aktif.</p>
            @error('channels')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            <template x-for="(ch, i) in channels" :key="i">
                <div class="rounded border border-zinc-200 p-3">
                    <div class="mb-2 flex items-center justify-between">
                        <span class="font-mono text-xs font-semibold text-zinc-700" x-text="'P' + (i + 1)"></span>
                        <button type="button" class="text-xs text-red-600 hover:underline" x-show="channels.length > 1" @click="channels.splice(i, 1)">Hapus</button>
                    </div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <label class="col-span-2 text-xs text-zinc-600">Nama<input type="text" :name="`channels[${i}][label]`" x-model="ch.label" maxlength="60" required class="field mt-1" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">Pin<select :name="`channels[${i}][pin]`" x-model.number="ch.pin" class="field mt-1 font-mono" :disabled="profile !== 'pressure'">
                            @foreach (\App\Models\DeviceChannel::ANALOG_PINS as $pin)<option value="{{ $pin }}">GPIO{{ $pin }}</option>@endforeach
                        </select></label>
                        <label class="text-xs text-zinc-600">Satuan<input type="text" :name="`channels[${i}][unit]`" x-model="ch.unit" maxlength="12" required class="field mt-1" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">Rentang min<input type="number" step="any" :name="`channels[${i}][min]`" x-model="ch.min" required class="{{ $field }}" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">Rentang maks<input type="number" step="any" :name="`channels[${i}][max]`" x-model="ch.max" required class="{{ $field }}" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">V pada min<input type="number" step="0.01" :name="`channels[${i}][v_min]`" x-model="ch.v_min" required class="{{ $field }}" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">V pada maks<input type="number" step="0.01" :name="`channels[${i}][v_max]`" x-model="ch.v_max" required class="{{ $field }}" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">Faktor pembagi<input type="number" step="0.001" :name="`channels[${i}][divider]`" x-model="ch.divider" required class="{{ $field }}" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">ALARM di bawah<input type="number" step="any" :name="`channels[${i}][rule_min]`" x-model="ch.rule_min" placeholder="—" class="{{ $field }}" :disabled="profile !== 'pressure'"></label>
                        <label class="text-xs text-zinc-600">ALARM di atas<input type="number" step="any" :name="`channels[${i}][rule_max]`" x-model="ch.rule_max" placeholder="—" class="{{ $field }}" :disabled="profile !== 'pressure'"></label>
                    </div>
                </div>
            </template>
            @foreach ($errors->getMessages() as $key => $messages)
                @if (str_starts_with($key, 'channels.'))<p class="text-xs text-red-600">P{{ ((int) explode('.', $key)[1]) + 1 }}: {{ $messages[0] }}</p>@endif
            @endforeach
            <button type="button" class="btn-secondary" x-show="channels.length < max" @click="channels.push({ ...defaults, pin: [32, 33, 34, 35, 36, 39].find(p => !channels.some(c => +c.pin === p)) ?? 34 })">+ Tambah sensor tekanan</button>
        </div>
    </section>

    <section class="space-y-4 border-t border-zinc-200 pt-6 lg:border-l lg:border-t-0 lg:pl-8 lg:pt-0">
        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Aturan deteksi perangkat ini</p>
            <p class="hint">Sesuaikan dengan penempatan perangkat. Server menilai setiap pembacaan dengan nilai ini.</p>
        </div>
        @php
            $ruleFields = [
                'temp_high' => ['Batas suhu inlet', '°C', '0.1', 'ALARM bila suhu inlet di atas nilai ini.', 'ac_temperature'],
                'delta_min' => ['ΔT minimum', '°C', '0.1', 'ALARM bila inlet − outlet di bawah nilai ini (AC tidak mendinginkan).', 'ac_temperature'],
                'confirm_seconds' => ['Konfirmasi ALARM', 'detik', '1', 'Kondisi abnormal harus bertahan selama ini.', null],
                'clear_seconds' => ['Konfirmasi NORMAL', 'detik', '1', 'Kondisi normal harus bertahan selama ini.', null],
                'online_timeout_seconds' => ['Batas offline', 'detik', '1', 'Dianggap offline bila tidak mengirim data selama ini.', null],
                'interval_seconds' => ['Interval pembacaan', 'detik', '1', 'Seberapa sering perangkat mengirim pembacaan (1–60).', null],
            ];
        @endphp
        <p class="hint" x-show="profile === 'pressure'">Batas ALARM tekanan diatur per sensor di sebelah kiri.</p>
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach ($ruleFields as $key => [$label, $unit, $step, $hint, $only])
                <div @if ($only) x-show="profile === '{{ $only }}'" @endif>
                    <x-input-label :for="$key" :value="$label" />
                    <div class="relative mt-1">
                        <input id="{{ $key }}" name="{{ $key }}" type="number" step="{{ $step }}" value="{{ $old($key) }}" required class="field pr-14 font-mono tabular-nums" @if ($only) :disabled="profile !== '{{ $only }}'" @endif>
                        <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-zinc-500">{{ $unit }}</span>
                    </div>
                    <p class="hint">{{ $hint }}</p>
                    <x-input-error :messages="$errors->get($key)" class="mt-1" />
                </div>
            @endforeach
        </div>
    </section>
</div>
