{{-- Device form shared by "Adopsi" and "Ubah". Needs $device, $form
     (App\Support\DeviceSetup::formValues), $probes (DS18B20 probes the board
     reported, each ['rom' => ..., 't' => ...]), $types (sensor types) and
     $firmware (the board's firmware version, when known). --}}
@php
    $old = fn (string $key) => old($key, $form[$key] ?? null);
    $channels = array_values(old('channels', $form['channels']));
    // Probes the board reported, plus addresses already saved but not seen now.
    $probeList = collect($probes)->keyBy('rom');
    $saved = array_filter(array_merge([$form['inlet_rom'], $form['outlet_rom']], array_column($form['channels'], 'rom')));
    foreach ($saved as $rom) {
        if (! $probeList->has($rom)) {
            $probeList[$rom] = ['rom' => $rom, 't' => null, 'missing' => true];
        }
    }
    $probeLabel = fn ($p) => $p['rom'].(isset($p['missing']) ? ' · tidak terdeteksi' : ($p['t'] === null ? ' · tidak terbaca' : ' · '.number_format($p['t'], 2).' °C'));
    $field = 'field mt-1 font-mono tabular-nums';
    // Drivers this board's firmware does not know yet.
    $tooOld = collect(\App\Models\SensorType::DRIVER_FIRMWARE)
        ->filter(fn ($needs) => $firmware && preg_match('/\A\d+\.\d+\.\d+/', $firmware) && version_compare($firmware, $needs, '<'))
        ->keys()->all();
    // Validation messages per sensor row.
    $rowErrors = [];
    foreach ($errors->getMessages() as $key => $messages) {
        if (preg_match('/\Achannels\.(\d+)\./', $key, $m)) {
            $rowErrors[(int) $m[1]][] = $messages[0];
        }
    }
@endphp
<div class="grid gap-x-8 gap-y-6 lg:grid-cols-2"
     x-data="deviceForm({
        profile: @js($old('profile')),
        channels: @js($channels),
        types: @js($types->map->toForm()->values()),
        probes: @js($probeList->values()->map(fn ($p) => ['rom' => $p['rom'], 'label' => $probeLabel($p)])),
        onewirePin: @js((int) $old('onewire_pin')),
        tooOld: @js($tooOld),
        errors: @js((object) $rowErrors),
        max: {{ \App\Support\DeviceSetup::MAX_CHANNELS }},
        analogPins: @js(\App\Models\DeviceChannel::ANALOG_PINS),
        digitalPins: @js(\App\Models\DeviceChannel::DIGITAL_PINS),
     })">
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
            <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Sensor</p>
            <p class="hint">Firmware yang sama membaca sensor yang dipilih di sini.</p>
        </div>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach (\App\Models\Device::PROFILES as $value => $label)
                <label class="flex cursor-pointer items-start gap-2 rounded border border-zinc-200 px-3 py-2" :class="profile === '{{ $value }}' ? 'border-azra-500 bg-azra-50' : ''">
                    <input type="radio" name="profile" value="{{ $value }}" x-model="profile" class="mt-0.5 border-zinc-300 text-azra-500 focus:ring-azra-500">
                    <span class="text-sm"><span class="font-medium text-zinc-800">{{ $label }}</span>
                        <span class="block text-xs text-zinc-500">{{ $value === 'ac_temperature' ? 'Dua probe suhu One-Wire (DS18B20): udara masuk dan keluar AC, dengan aturan ΔT.' : '1–'.\App\Support\DeviceSetup::MAX_CHANNELS.' sensor; pilih jenis tiap sensor dari daftar "Jenis sensor".' }}</span></span>
                </label>
            @endforeach
        </div>
        <x-input-error :messages="$errors->get('profile')" class="mt-1" />

        {{-- AC temperature: pick the probes --}}
        <template x-if="profile === 'ac_temperature'">
            <div class="space-y-4">
                @if ($probeList->isEmpty())
                    <p class="notice-warn text-xs">Belum ada probe suhu One-Wire yang dilaporkan papan ini. Pasang probe, tunggu ±30 detik, lalu muat ulang halaman. Probe juga bisa dipilih nanti.</p>
                @else
                    <p class="hint">Tidak yakin probe mana? Panaskan satu probe (genggam atau dekatkan korek), muat ulang halaman, lalu lihat suhu mana yang naik.</p>
                @endif
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['inlet_rom' => 'Probe INLET (udara masuk)', 'outlet_rom' => 'Probe OUTLET (udara keluar)'] as $key => $label)
                        <div>
                            <x-input-label :for="$key" :value="$label" />
                            <select id="{{ $key }}" name="{{ $key }}" class="field mt-1 font-mono text-xs">
                                <option value="">— belum dipilih —</option>
                                @foreach ($probeList as $p)
                                    <option value="{{ $p['rom'] }}" @selected($old($key) === $p['rom'])>{{ $probeLabel($p) }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get($key)" class="mt-1" />
                        </div>
                    @endforeach
                </div>
            </div>
        </template>

        {{-- General sensors: one row per sensor, type picked from the list --}}
        <template x-if="profile === 'sensors'">
            <div class="space-y-3">
                @if ($types->isEmpty())
                    <p class="notice-warn text-xs">Belum ada jenis sensor. Tambahkan dulu di <a href="{{ route('sensor-types.index') }}" class="underline">Jenis sensor</a>.</p>
                @endif
                @error('channels')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                <template x-for="(ch, i) in channels" :key="ch._uid">
                    <div class="rounded border border-zinc-200 p-3">
                        <div class="mb-2 flex items-center justify-between">
                            <span class="font-mono text-xs font-semibold text-zinc-700" x-text="'S' + (i + 1)"></span>
                            <button type="button" class="text-xs text-red-600 hover:underline" x-show="channels.length > 1" @click="channels.splice(i, 1)">Hapus</button>
                        </div>
                        <div class="grid grid-cols-2 gap-3 2xl:grid-cols-4">
                            <label class="col-span-2 text-xs text-zinc-600">Jenis sensor
                                <select :name="`channels[${i}][sensor_type_id]`" x-model.number="ch.sensor_type_id" @change="applyType(ch)" required class="field mt-1">
                                    <template x-for="t in types" :key="t.id"><option :value="t.id" x-text="t.name" :selected="t.id === ch.sensor_type_id"></option></template>
                                </select>
                            </label>
                            <label class="col-span-2 text-xs text-zinc-600">Nama<input type="text" :name="`channels[${i}][label]`" x-model="ch.label" maxlength="60" required class="field mt-1"></label>

                            <template x-if="driverOf(ch) === 'ds18b20'">
                                <label class="col-span-2 text-xs text-zinc-600">Probe <span class="text-amber-700" x-show="probes.length === 0">(papan belum melaporkan probe; pilih nanti)</span>
                                    <select :name="`channels[${i}][rom]`" x-model="ch.rom" class="field mt-1 font-mono text-xs">
                                        <option value="">— belum dipilih —</option>
                                        <template x-for="p in probes" :key="p.rom"><option :value="p.rom" x-text="p.label" :selected="p.rom === ch.rom"></option></template>
                                    </select>
                                </label>
                            </template>
                            <template x-if="driverOf(ch) === 'analog' || driverOf(ch) === 'digital'">
                                <label class="text-xs text-zinc-600">Pin
                                    <select :name="`channels[${i}][pin]`" x-model.number="ch.pin" class="field mt-1 font-mono">
                                        <template x-for="p in pinsFor(ch)" :key="p"><option :value="p" x-text="'GPIO' + p" :selected="p === ch.pin"></option></template>
                                    </select>
                                </label>
                            </template>
                            <template x-if="driverOf(ch) !== 'digital'">
                                <label class="text-xs text-zinc-600">Satuan<input type="text" :name="`channels[${i}][unit]`" x-model="ch.unit" maxlength="12" required class="field mt-1"></label>
                            </template>

                            <template x-if="driverOf(ch) === 'analog'">
                                <div class="col-span-2 grid grid-cols-2 gap-3 2xl:col-span-4 2xl:grid-cols-4">
                                    <label class="text-xs text-zinc-600">Rentang min<input type="number" step="any" :name="`channels[${i}][min]`" x-model="ch.min" required class="{{ $field }}"></label>
                                    <label class="text-xs text-zinc-600">Rentang maks<input type="number" step="any" :name="`channels[${i}][max]`" x-model="ch.max" required class="{{ $field }}"></label>
                                    <label class="text-xs text-zinc-600">V pada min<input type="number" step="0.01" :name="`channels[${i}][v_min]`" x-model="ch.v_min" required class="{{ $field }}"></label>
                                    <label class="text-xs text-zinc-600">V pada maks<input type="number" step="0.01" :name="`channels[${i}][v_max]`" x-model="ch.v_max" required class="{{ $field }}"></label>
                                    <label class="text-xs text-zinc-600">Faktor pembagi<input type="number" step="0.001" :name="`channels[${i}][divider]`" x-model="ch.divider" required class="{{ $field }}"></label>
                                </div>
                            </template>
                            <template x-if="driverOf(ch) !== 'digital'">
                                <div class="col-span-2 grid grid-cols-2 gap-3">
                                    <label class="text-xs text-zinc-600">ALARM di bawah<input type="number" step="any" :name="`channels[${i}][rule_min]`" x-model="ch.rule_min" placeholder="—" class="{{ $field }}"></label>
                                    <label class="text-xs text-zinc-600">ALARM di atas<input type="number" step="any" :name="`channels[${i}][rule_max]`" x-model="ch.rule_max" placeholder="—" class="{{ $field }}"></label>
                                </div>
                            </template>

                            <template x-if="driverOf(ch) === 'digital'">
                                <div class="col-span-2 grid grid-cols-2 gap-3 2xl:col-span-4 2xl:grid-cols-4">
                                    <label class="text-xs text-zinc-600">Resistor<select :name="`channels[${i}][pull]`" x-model="ch.pull" class="field mt-1">
                                        @foreach (\App\Models\SensorType::PULLS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                    </select></label>
                                    <label class="text-xs text-zinc-600">Aktif bila pin<select :name="`channels[${i}][active_low]`" x-model="ch.active_low" class="field mt-1 font-mono">
                                        <option value="0">HIGH</option><option value="1">LOW</option>
                                    </select></label>
                                    <label class="text-xs text-zinc-600">Teks aktif<input type="text" :name="`channels[${i}][on_label]`" x-model="ch.on_label" maxlength="30" required class="field mt-1"></label>
                                    <label class="text-xs text-zinc-600">Teks tidak aktif<input type="text" :name="`channels[${i}][off_label]`" x-model="ch.off_label" maxlength="30" required class="field mt-1"></label>
                                    <label class="col-span-2 text-xs text-zinc-600">ALARM<select :name="`channels[${i}][alarm_when]`" x-model="ch.alarm_when" class="field mt-1">
                                        <option value="">Tidak pernah (hanya tampil)</option>
                                        @foreach (\App\Models\SensorType::ALARM_WHEN as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                    </select></label>
                                </div>
                            </template>
                        </div>
                        <p class="mt-2 text-xs text-amber-700" x-show="tooOld.includes(driverOf(ch))">Firmware papan ini belum mendukung jenis sensor ini. Perbarui firmware papan dulu.</p>
                        <p class="mt-2 text-xs text-amber-700" x-show="driverOf(ch) === 'digital' && ch.pull !== 'none' && [34, 35, 36, 39].includes(+ch.pin)">GPIO34–39 tidak punya pull-up/pull-down internal: pasang resistor luar dan pilih "Tanpa".</p>
                        <template x-for="msg in (errors[ch._row] || [])"><p class="mt-1 text-xs text-red-600" x-text="msg"></p></template>
                    </div>
                </template>
                <button type="button" class="btn-secondary" x-show="channels.length < max && types.length > 0" @click="addSensor()">+ Tambah sensor</button>
                <p class="hint">Sensor analog: hanya GPIO32–39 (ADC1) yang bisa dibaca saat Wi-Fi aktif, dan ADC ESP32 hanya membaca sampai ±3.1 V; keluaran lebih tinggi harus lewat pembagi tegangan. <a href="{{ route('sensor-types.index') }}" class="text-azra-500 hover:underline">Kelola jenis sensor</a>.</p>
            </div>
        </template>

        {{-- Data pin shared by all One-Wire probes --}}
        <template x-if="true">
            <div class="max-w-xs">
                <x-input-label for="onewire_pin" value="Pin data One-Wire" />
                <select id="onewire_pin" name="onewire_pin" x-model.number="onewirePin" class="field mt-1 font-mono">
                    @foreach (\App\Support\DeviceSetup::ONEWIRE_PINS as $pin)
                        <option value="{{ $pin }}" @selected((int) $old('onewire_pin') === $pin)>GPIO{{ $pin }}</option>
                    @endforeach
                </select>
                <p class="hint">Bawaan GPIO4. Semua probe suhu One-Wire (mis. DS18B20) memakai pin ini; pin ini tidak bisa dipakai sensor lain.</p>
                <x-input-error :messages="$errors->get('onewire_pin')" class="mt-1" />
            </div>
        </template>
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
        <p class="hint" x-show="profile === 'sensors'">Batas ALARM diatur per sensor di sebelah kiri.</p>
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

@once
<script>
    // Sensor rows of the device form. Picking a sensor type fills in its
    // starting values; a pin not yet used is chosen for analog/digital.
    function deviceForm(init) {
        let uid = 0;
        const typeOf = (ch) => init.types.find((t) => t.id === +ch.sensor_type_id);
        const rows = init.channels.map((ch, row) => {
            const t = typeOf(ch);
            return { ...ch, sensor_type_id: +ch.sensor_type_id, active_low: ch.active_low === true || ch.active_low === '1' || ch.active_low === 1 ? '1' : '0',
                alarm_when: ch.alarm_when ?? '', pin: ch.pin === undefined ? undefined : +ch.pin,
                _uid: ++uid, _row: row, _typeName: t?.name };
        });
        return {
            ...init,
            channels: rows,
            init() {
                this.channels.forEach((ch) => { if (this.hasPin(ch) && !ch.pin) ch.pin = this.freePin(ch); });
            },
            driverOf(ch) { return typeOf(ch)?.driver; },
            hasPin(ch) { return ['analog', 'digital'].includes(this.driverOf(ch)); },
            // The DS18B20 data pin is always driven by the board, so it is never free.
            oneWireUsed() { return true; },
            pinsFor(ch) {
                if (this.driverOf(ch) === 'analog') return this.analogPins;
                return this.digitalPins.filter((p) => !this.oneWireUsed() || p !== this.onewirePin || ch.pin === p);
            },
            freePin(ch) {
                const used = this.channels.filter((c) => c !== ch && this.hasPin(c)).map((c) => +c.pin);
                if (this.oneWireUsed()) used.push(this.onewirePin);
                return this.pinsFor(ch).find((p) => !used.includes(p)) ?? this.pinsFor(ch)[0];
            },
            applyType(ch) {
                const t = typeOf(ch);
                if (!t) return;
                const keepLabel = ch.label && ch.label !== ch._typeName;
                const d = t.defaults;
                Object.assign(ch, { ...d, sensor_type_id: t.id, label: keepLabel ? ch.label : t.name, _typeName: t.name,
                    active_low: d.active_low ? '1' : '0', alarm_when: d.alarm_when ?? '', rom: ch.rom ?? '' });
                ch.pin = undefined;
                if (this.hasPin(ch)) ch.pin = this.freePin(ch);
                ch._row = -1;  // old messages no longer apply
            },
            addSensor() {
                const last = this.channels[this.channels.length - 1];
                const ch = { sensor_type_id: last ? last.sensor_type_id : this.types[0].id, label: '', _uid: ++uid, _row: -1 };
                this.channels.push(ch);
                this.applyType(this.channels[this.channels.length - 1]);
            },
        };
    }
</script>
@endonce
