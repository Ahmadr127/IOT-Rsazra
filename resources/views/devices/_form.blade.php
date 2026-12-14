{{-- Device form shared by "Daftarkan" and "Ubah". Needs $device, $form
     (App\Support\DeviceSetup::detectedFormValues: values, sensor rows filled
     in from what the board found, and dropped / added / notes), $probes
     (DS18B20 probes the board reported, each ['rom' => ..., 't' => ...]),
     $detection (App\Support\SensorDetection), $detectionUrl, $reportedAt,
     $types (sensor types) and $firmware (the board's firmware version, when
     known). Optional $adopting: the registration page (its outer x-data has
     "target": new device or replace the board of an existing one).

     Kept simple on purpose: a board with DS18B20 / AM2301 sensors only
     needs a name and a location. Everything technical (sensor type, ROM,
     GPIO, timers, manual sensors) is under "Pengaturan tambahan". The
     One-Wire data pin is asked only while a sensor row is read over
     One-Wire. --}}
@php
    $adopting = $adopting ?? false;
    $old = fn (string $key) => old($key, $form[$key] ?? null);
    $channels = array_values(old('channels', $form['channels']));
    // Probes the board reported, plus addresses in the rows but not seen now.
    $probeList = collect($probes)->keyBy('rom');
    foreach (array_filter(array_column($channels, 'rom')) as $rom) {
        if (! $probeList->has($rom)) {
            $probeList[$rom] = ['rom' => $rom, 't' => null, 'missing' => true];
        }
    }
    $probeLabel = fn ($p) => $p['rom'].(isset($p['missing']) ? ' · tidak terdeteksi' : ($p['t'] === null ? ' · tidak terbaca' : ' · '.number_format($p['t'], 2).' °C'));
    $dhtFound = collect($detection->dht)->mapWithKeys(fn ($d) => [(int) $d['pin'] => $d['model'] ?? 'DHT'])->all();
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
    // "Pengaturan tambahan" opens by itself when one of its fields has an error.
    $openAdvanced = collect($errors->keys())->contains(fn ($k) => ! preg_match('/\A(name|location|channels|channels\.\d+\.(label|rule_min|rule_max))\z/', $k))
        || ($adopting && old('target', 'new') !== 'new');
    $disabledWhenReplacing = $adopting ? ':disabled="target !== \'new\'"' : '';
@endphp
<div class="space-y-6"
     x-data="deviceForm({
        channels: @js($channels),
        types: @js($types->map->toForm()->values()),
        probes: @js($probeList->values()->map(fn ($p) => ['rom' => $p['rom'], 'label' => $probeLabel($p)])),
        dhtFound: @js((object) $dhtFound),
        onewirePin: @js((int) $old('onewire_pin')),
        tooOld: @js($tooOld),
        errors: @js((object) $rowErrors),
        max: {{ \App\Support\DeviceSetup::MAX_CHANNELS }},
        analogPins: @js(\App\Models\DeviceChannel::ANALOG_PINS),
        digitalPins: @js(\App\Models\DeviceChannel::DIGITAL_PINS),
        dhtPins: @js(\App\Models\DeviceChannel::DHT_PINS),
        advanced: @js($openAdvanced),
     })">
    <fieldset class="space-y-6" {!! $disabledWhenReplacing !!} @if ($adopting) x-show="target === 'new'" @endif>
        <p class="text-xs text-zinc-500"><x-required /> wajib diisi</p>
        <div class="grid max-w-3xl gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="name">Nama perangkat <x-required /></x-input-label>
                <x-text-input id="name" name="name" type="text" class="mt-1" :value="old('name', $device->name)" required maxlength="150" placeholder="AC Ruang Server Lt. 2" autofocus />
                <p class="hint">Nama yang tampil di seluruh website. Bisa diubah kapan saja.</p>
                <x-input-error :messages="$errors->get('name')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="location">Lokasi <x-required /></x-input-label>
                <x-text-input id="location" name="location" type="text" class="mt-1" :value="old('location', $device->location)" required maxlength="150" placeholder="Ruang server Lt. 2" />
                <p class="hint">Tempat perangkat dipasang.</p>
                <x-input-error :messages="$errors->get('location')" class="mt-1" />
            </div>
        </div>

        <section class="space-y-3">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Sensor <x-required /></p>
                <p class="hint">Minimal satu sensor. Diisi otomatis dari sensor yang ditemukan papan. Batas ALARM bisa diubah; kosongkan bila tidak perlu alarm.</p>
            </div>
            @include('devices._detection')

            @if ($form['dropped'] ?? [])
                <p class="notice-warn text-xs">Tidak terdeteksi lagi oleh papan, jadi dihapus dari daftar: <b>{{ implode(', ', $form['dropped']) }}</b>. Simpan untuk menghapusnya dari perangkat, atau klik Batal bila sensornya hanya sedang dilepas.</p>
            @endif
            @if ($form['added'] ?? [])
                <p class="notice-ok text-xs">Sensor baru terdeteksi dan ditambahkan: <b>{{ implode(', ', $form['added']) }}</b>.</p>
            @endif
            @foreach ($form['notes'] ?? [] as $note)
                <p class="notice-warn text-xs">{{ $note }}</p>
            @endforeach
            @if ($types->isEmpty())
                <p class="notice-warn text-xs">Belum ada jenis sensor. Tambahkan dulu di <a href="{{ route('sensor-types.index') }}" class="underline">Jenis sensor</a>.</p>
            @endif
            @error('channels')<p class="text-xs text-red-600">{{ $message }}</p>@enderror

            {{-- One row per sensor --}}
            <template x-for="(ch, i) in channels" :key="ch._uid">
                <div class="rounded border border-zinc-200 p-3">
                    {{-- Keeps the sensor's history when rows are added or removed --}}
                    <input type="hidden" :name="`channels[${i}][key]`" :value="ch.key || ''">
                    <input type="hidden" :name="`channels[${i}][driver]`" :value="driverOf(ch) || ''">
                    <template x-if="driverOf(ch) === 'dht' && typeOf(ch)?.driver !== 'dht'">
                        <input type="hidden" :name="`channels[${i}][measure]`" value="temperature">
                    </template>

                    <div class="flex flex-wrap items-end gap-3">
                        <label class="w-full text-xs text-zinc-600 sm:w-64">Nama sensor <x-required /><input type="text" :name="`channels[${i}][label]`" x-model="ch.label" maxlength="60" required class="field mt-1"></label>
                        <div class="flex-1 pb-1.5 text-xs">
                            <span class="tag" x-text="typeOf(ch)?.name || 'jenis belum dipilih'"></span>
                            <span class="ml-1 font-mono tabular-nums text-zinc-500" x-show="ch.reading" x-text="'sekarang ' + ch.reading"></span>
                        </div>
                        <template x-if="driverOf(ch) && driverOf(ch) !== 'digital'">
                            <div class="flex max-w-xs flex-wrap gap-x-3 gap-y-1">
                                <label class="w-28 text-xs text-zinc-600">ALARM di bawah<input type="number" step="any" :name="`channels[${i}][rule_min]`" x-model="ch.rule_min" data-step-from-placeholder :placeholder="limitHint(ch, 'rule_min')" class="{{ $field }}"></label>
                                <label class="w-28 text-xs text-zinc-600">ALARM di atas<input type="number" step="any" :name="`channels[${i}][rule_max]`" x-model="ch.rule_max" data-step-from-placeholder :placeholder="limitHint(ch, 'rule_max')" class="{{ $field }}"></label>
                                <p class="w-full text-[0.6875rem] text-zinc-500"><span x-show="(ch.rule_min ?? '') === '' || (ch.rule_max ?? '') === ''">Kosong = ikut batas jenis sensor</span><span x-show="(ch.rule_min ?? '') !== '' &amp;&amp; (ch.rule_max ?? '') !== ''">Batas sendiri, jenis sensor</span><span x-show="typeOf(ch)?.rule_min != null || typeOf(ch)?.rule_max != null" x-text="' (' + limitHint(ch, 'rule_min') + ' – ' + limitHint(ch, 'rule_max') + ')'"></span>.</p>
                            </div>
                        </template>
                        <button type="button" class="pb-2 text-xs text-red-600 hover:underline" x-show="channels.length > 1" @click="channels.splice(i, 1)">Hapus</button>
                    </div>

                    {{-- Technical details, shown when "Pengaturan tambahan" is open (always sent) --}}
                    <div class="mt-3 grid grid-cols-2 gap-3 border-t border-dashed border-zinc-200 pt-3 2xl:grid-cols-4" x-show="advanced" x-cloak>
                        <label class="col-span-2 text-xs text-zinc-600">Jenis sensor <x-required />
                            <select :name="`channels[${i}][sensor_type_id]`" x-model.number="ch.sensor_type_id" @change="applyType(ch)" required class="field mt-1">
                                <option value="" disabled :selected="!ch.sensor_type_id">— pilih jenis sensor —</option>
                                <template x-for="t in types" :key="t.id"><option :value="t.id" x-text="t.name" :selected="t.id === ch.sensor_type_id"></option></template>
                            </select>
                        </label>
                        <template x-if="typeOf(ch)?.driver === 'ds18b20'">
                            <label class="col-span-2 text-xs text-zinc-600">Dibaca dari
                                <select x-model="ch.driver" @change="changeSource(ch)" class="field mt-1">
                                    <option value="ds18b20">One-Wire (DS18B20)</option>
                                    <option value="dht">DHT (AM2301 / DHT22), nilai suhu</option>
                                </select>
                            </label>
                        </template>

                        <template x-if="driverOf(ch) === 'ds18b20'">
                            <label class="col-span-2 text-xs text-zinc-600">Sensor One-Wire <span class="text-amber-700" x-show="probes.length === 0">(papan belum melaporkan sensor; pilih nanti)</span>
                                <select :name="`channels[${i}][rom]`" x-model="ch.rom" class="field mt-1 font-mono text-xs">
                                    <option value="">— belum dipilih —</option>
                                    <template x-for="p in probes" :key="p.rom"><option :value="p.rom" x-text="p.label" :selected="p.rom === ch.rom"></option></template>
                                </select>
                            </label>
                        </template>
                        <template x-if="hasPin(ch)">
                            <label class="text-xs text-zinc-600">Pin
                                <select :name="`channels[${i}][pin]`" x-model.number="ch.pin" class="field mt-1 font-mono">
                                    <template x-for="p in pinsFor(ch)" :key="p"><option :value="p" x-text="pinLabel(ch, p)" :selected="p === ch.pin"></option></template>
                                </select>
                            </label>
                        </template>
                        <template x-if="typeOf(ch)?.driver === 'dht'">
                            <label class="text-xs text-zinc-600">Nilai
                                <select :name="`channels[${i}][measure]`" x-model="ch.measure" class="field mt-1">
                                    @foreach (\App\Models\SensorType::MEASURES as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                </select>
                            </label>
                        </template>
                        <template x-if="driverOf(ch) && driverOf(ch) !== 'digital'">
                            <label class="text-xs text-zinc-600">Satuan<input type="text" :name="`channels[${i}][unit]`" x-model="ch.unit" maxlength="12" class="field mt-1"></label>
                        </template>

                        <template x-if="driverOf(ch) === 'analog'">
                            <div class="col-span-2 grid grid-cols-2 gap-3 2xl:col-span-4 2xl:grid-cols-4">
                                <label class="text-xs text-zinc-600">Rentang min<input type="number" step="any" :name="`channels[${i}][min]`" x-model="ch.min" class="{{ $field }}"></label>
                                <label class="text-xs text-zinc-600">Rentang maks<input type="number" step="any" :name="`channels[${i}][max]`" x-model="ch.max" class="{{ $field }}"></label>
                                <label class="text-xs text-zinc-600">V pada min<input type="number" step="0.01" :name="`channels[${i}][v_min]`" x-model="ch.v_min" class="{{ $field }}"></label>
                                <label class="text-xs text-zinc-600">V pada maks<input type="number" step="0.01" :name="`channels[${i}][v_max]`" x-model="ch.v_max" class="{{ $field }}"></label>
                                <label class="text-xs text-zinc-600">Faktor pembagi<input type="number" step="0.001" :name="`channels[${i}][divider]`" x-model="ch.divider" class="{{ $field }}"></label>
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
                                <label class="text-xs text-zinc-600">Teks aktif<input type="text" :name="`channels[${i}][on_label]`" x-model="ch.on_label" maxlength="30" class="field mt-1"></label>
                                <label class="text-xs text-zinc-600">Teks tidak aktif<input type="text" :name="`channels[${i}][off_label]`" x-model="ch.off_label" maxlength="30" class="field mt-1"></label>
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
            <button type="button" class="btn-secondary" x-show="advanced && channels.length < max && types.length > 0" x-cloak @click="addSensor()">+ Tambah sensor manual</button>
        </section>
    </fieldset>

    {{-- Same form, just folded: no box of its own, section headings and grid
         as above, so opening it reads as the rest of the form. --}}
    <details class="group border-t border-zinc-200 pt-5" @if ($openAdvanced) open @endif @toggle="advanced = $el.open">
        <summary class="flex cursor-pointer select-none list-none items-start gap-2 [&::-webkit-details-marker]:hidden">
            <svg class="mt-px h-3.5 w-3.5 shrink-0 text-azra-700 transition-transform group-open:rotate-90" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
            <span>
                <span class="block text-xs font-semibold uppercase tracking-wider text-azra-700">Pengaturan tambahan (opsional)</span>
                <span class="hint block">Detail teknis sensor, sensor manual (analog / digital), deskripsi, aturan waktu{{ $adopting ? ', gantikan papan lama' : '' }}.</span>
            </span>
        </summary>
        <div class="mt-6 space-y-6">
            @if ($adopting)
                <div class="max-w-md space-y-2">
                    <x-input-label for="target" value="Daftarkan sebagai" />
                    <select id="target" name="target" x-model="target" class="field text-sm">
                        <option value="new">Perangkat baru</option>
                        @foreach ($existing as $d)
                            <option value="{{ $d->id }}">Gantikan papan {{ $d->name }} ({{ $d->identifier }})</option>
                        @endforeach
                    </select>
                    <p class="hint" x-show="target !== 'new'">Riwayat, aturan dan pengaturan sensor perangkat itu tetap; login lamanya diganti, jadi papan lama (bila masih menyala) tidak bisa masuk lagi. Bila sensor di papan ini berbeda, halaman Ubah menunjukkannya setelah pendaftaran.</p>
                    <dl class="grid grid-cols-3 gap-2 text-xs text-zinc-500">
                        <div><dt>MAC</dt><dd class="font-mono text-zinc-700">{{ $pending->mac_address }}</dd></div>
                        <div><dt>Kode</dt><dd class="font-mono text-zinc-700">{{ $pending->code }}</dd></div>
                        <div><dt>Firmware</dt><dd class="font-mono text-zinc-700">{{ $pending->firmware_version ?: '—' }}</dd></div>
                    </dl>
                </div>
            @endif

            <fieldset class="grid gap-x-8 gap-y-6 lg:grid-cols-2" {!! $disabledWhenReplacing !!}>
                <section class="space-y-4">
                    <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Identitas</p>
                    {{-- The identifier is made by the server and is the device's MQTT login and topic name, so it never changes. --}}
                    <p class="text-[0.6875rem] text-zinc-400">ID teknis: @if ($device->exists)<span class="font-mono">{{ $device->identifier }}</span> (login MQTT dan nama topik, tetap)@else dibuat otomatis saat pendaftaran @endif</p>
                    <div>
                        <x-input-label for="description" value="Deskripsi" />
                        <textarea id="description" name="description" rows="2" maxlength="2000" class="field mt-1">{{ old('description', $device->description) }}</textarea>
                        <x-input-error :messages="$errors->get('description')" class="mt-1" />
                    </div>
                    <label class="inline-flex items-start gap-2">
                        <input type="hidden" name="is_enabled" value="0">
                        <input type="checkbox" name="is_enabled" value="1" @checked(old('is_enabled', $device->exists ? $device->is_enabled : true)) class="mt-0.5 rounded-sm border-zinc-300 text-azra-500 focus:ring-azra-500">
                        <span class="text-sm"><span class="font-medium text-zinc-800">Aktif</span><span class="block text-xs text-zinc-500">Perangkat nonaktif tidak dapat mengirim data.</span></span>
                    </label>

                    <div class="pt-2">
                        <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Pin sensor</p>
                        <p class="hint">Detail tiap sensor (jenis, ROM One-Wire, GPIO) tampil di daftar Sensor di atas selama bagian ini terbuka; sensor analog dan digital ditambahkan dengan "+ Tambah sensor manual".</p>
                    </div>
                    {{-- Data pin shared by all One-Wire probes: only asked while a sensor is read over One-Wire.
                         Still sent when hidden, so the device keeps its pin (the board reserves it anyway). --}}
                    <div class="max-w-xs" x-show="usesOneWire()" x-cloak>
                        <x-input-label for="onewire_pin" value="Pin data One-Wire" />
                        <select id="onewire_pin" name="onewire_pin" x-model.number="onewirePin" class="field mt-1 font-mono">
                            @foreach (\App\Support\DeviceSetup::ONEWIRE_PINS as $pin)
                                <option value="{{ $pin }}" @selected((int) $old('onewire_pin') === $pin)>GPIO{{ $pin }}</option>
                            @endforeach
                        </select>
                        <p class="hint">Bawaan GPIO4. Semua sensor One-Wire memakai pin ini; pin ini tidak bisa dipakai sensor lain.</p>
                        <x-input-error :messages="$errors->get('onewire_pin')" class="mt-1" />
                    </div>
                    <p class="hint">AM2301 / DHT22: papan mencarinya sendiri di GPIO25, 26 dan 27. Kabel: merah = 3.3 V, hitam = GND, kuning = DATA ke salah satu pin itu, dengan resistor pull-up 4.7 kΩ dari DATA ke 3.3 V.</p>
                    <p class="hint">Sensor analog: hanya GPIO32–39 (ADC1) yang bisa dibaca saat Wi-Fi aktif, dan ADC ESP32 hanya membaca sampai ±3.1 V; keluaran lebih tinggi harus lewat pembagi tegangan. <a href="{{ route('sensor-types.index') }}" class="text-azra-500 hover:underline">Kelola jenis sensor</a>.</p>
                </section>

                <section class="space-y-4 border-t border-zinc-200 pt-6 lg:border-l lg:border-t-0 lg:pl-8 lg:pt-0">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Aturan waktu perangkat ini</p>
                        <p class="hint">Server menilai setiap pembacaan dengan nilai ini. Batas ALARM diatur per sensor.</p>
                    </div>
                    @php
                        $ruleFields = [
                            'confirm_seconds' => ['Konfirmasi ALARM', 'detik', 'Kondisi abnormal harus bertahan selama ini.'],
                            'clear_seconds' => ['Konfirmasi NORMAL', 'detik', 'Kondisi normal harus bertahan selama ini.'],
                            'online_timeout_seconds' => ['Batas offline', 'detik', 'Dianggap offline bila tidak mengirim data selama ini.'],
                            'interval_seconds' => ['Interval pembacaan', 'detik', 'Seberapa sering perangkat mengirim pembacaan (1–60).'],
                        ];
                    @endphp
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach ($ruleFields as $key => [$label, $unit, $hint])
                            <div>
                                <x-input-label :for="$key" :value="$label" />
                                <div class="relative mt-1">
                                    <input id="{{ $key }}" name="{{ $key }}" type="number" step="1" value="{{ $old($key) }}" class="field pr-14 font-mono tabular-nums">
                                    <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-zinc-500">{{ $unit }}</span>
                                </div>
                                <p class="hint">{{ $hint }}</p>
                                <x-input-error :messages="$errors->get($key)" class="mt-1" />
                            </div>
                        @endforeach
                    </div>
                </section>
            </fieldset>
        </div>
    </details>
</div>

@once
<script>
    // Sensor rows of the device form. Picking a sensor type fills in its
    // starting values; a pin not yet used is chosen for analog/digital/DHT.
    function deviceForm(init) {
        let uid = 0;
        const typeOf = (ch) => init.types.find((t) => t.id === +ch.sensor_type_id);
        const rows = init.channels.map((ch, row) => {
            const t = typeOf(ch);
            return { ...ch, sensor_type_id: ch.sensor_type_id ? +ch.sensor_type_id : '', active_low: ch.active_low === true || ch.active_low === '1' || ch.active_low === 1 ? '1' : '0',
                alarm_when: ch.alarm_when ?? '', pin: ch.pin === undefined || ch.pin === null ? undefined : +ch.pin,
                driver: ch.driver || t?.driver || '', measure: ch.measure ?? t?.defaults?.measure,
                _uid: ++uid, _row: row, _typeName: t?.name };
        });
        return {
            ...init,
            channels: rows,
            init() {
                this.channels.forEach((ch) => { if (this.hasPin(ch) && !ch.pin) ch.pin = this.freePin(ch); });
            },
            typeOf,
            // A One-Wire temperature type may be read from a DHT instead.
            driverOf(ch) {
                const t = typeOf(ch);
                if (!t) return undefined;
                return t.driver === 'ds18b20' && ch.driver === 'dht' ? 'dht' : t.driver;
            },
            // A sensor row read over One-Wire (DS18B20): only then is the data pin asked.
            usesOneWire() { return this.channels.some((ch) => this.driverOf(ch) === 'ds18b20'); },
            hasPin(ch) { return ['analog', 'digital', 'dht'].includes(this.driverOf(ch)); },
            pinsFor(ch) {
                const d = this.driverOf(ch);
                if (d === 'analog') return this.analogPins;
                // The One-Wire data pin is always driven by the board, so it is never free.
                const list = d === 'dht' ? this.dhtPins : this.digitalPins;
                return list.filter((p) => p !== this.onewirePin || ch.pin === p);
            },
            pinLabel(ch, p) {
                return 'GPIO' + p + (this.driverOf(ch) === 'dht' && this.dhtFound[p] ? ' · ' + this.dhtFound[p] + ' terdeteksi' : '');
            },
            freePin(ch) {
                const used = this.channels.filter((c) => c !== ch && this.hasPin(c)).map((c) => +c.pin);
                used.push(this.onewirePin);
                if (this.driverOf(ch) === 'dht') {
                    const found = Object.keys(this.dhtFound).map(Number).find((p) => !used.includes(p));
                    if (found) return found;
                }
                return this.pinsFor(ch).find((p) => !used.includes(p)) ?? this.pinsFor(ch)[0];
            },
            changeSource(ch) {
                ch.pin = undefined;
                ch.key = '';  // read from another sensor: its own history
                if (ch.driver === 'dht') { ch.measure = 'temperature'; ch.pin = this.freePin(ch); }
                ch.reading = null;
            },
            // The type's limit shown greyed in an empty field: that is the one in force.
            limitHint(ch, k) {
                const v = typeOf(ch)?.[k];
                return v == null ? '—' : String(+v);
            },
            applyType(ch) {
                const t = typeOf(ch);
                if (!t) return;
                const keepLabel = ch.label && ch.label !== ch._typeName;
                const d = t.defaults;
                Object.assign(ch, { ...d, sensor_type_id: t.id, label: keepLabel ? ch.label : t.name, _typeName: t.name,
                    active_low: d.active_low ? '1' : '0', alarm_when: d.alarm_when ?? '', rom: ch.rom ?? '', driver: t.driver, reading: null });
                ch.pin = undefined;
                ch.key = '';  // a different sensor starts its own history
                if (this.hasPin(ch)) ch.pin = this.freePin(ch);
                ch._row = -1;  // old messages no longer apply
            },
            addSensor() {
                const last = this.channels[this.channels.length - 1];
                const ch = { sensor_type_id: last ? last.sensor_type_id : (this.types[0]?.id ?? ''), label: '', _uid: ++uid, _row: -1 };
                this.channels.push(ch);
                this.applyType(this.channels[this.channels.length - 1]);
            },
        };
    }
</script>
@endonce
