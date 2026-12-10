<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('sensor-types.index') }}" class="text-zinc-500 hover:text-zinc-900">Jenis sensor</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">{{ $type->exists ? $type->name : 'Tambah' }}</h1></div>
    </x-slot>

        @php
        // Values for every driver, so switching driver shows sensible starting values.
        $defaults = [];
        foreach (\App\Models\SensorType::DRIVER_DEFAULTS as $d) {
            $defaults += $d['settings'];
        }
        $current = ($type->settings ?? []) + $defaults;
        $v = fn (string $key) => old($key, match ($key) {
            'name', 'description', 'driver' => $type->{$key},
            'unit' => $type->unit ?? '',
            'decimals' => $type->decimals ?? 2,
            'rule_min', 'rule_max', 'range_min', 'range_max' => $type->{$key},
            'display' => $type->display ?? \App\Models\SensorType::defaultDisplay((string) $type->driver),
            default => $current[$key] ?? null,
        });
        $used = $type->channels_count ?? 0;
        $field = 'field mt-1 font-mono tabular-nums';
        $err = fn (string $key) => $errors->first($key);
    @endphp

    <form method="POST" action="{{ $type->exists ? route('sensor-types.update', $type) : route('sensor-types.store') }}" class="panel"
          x-data="{ driver: @js($v('driver')), display: @js($v('display')), displays: @js(\App\Models\SensorType::DRIVER_DISPLAYS) }"
          x-effect="if (!(displays[driver] ?? []).includes(display)) display = (displays[driver] ?? ['gauge'])[0]">
        @csrf
        @if ($type->exists) @method('PUT') @endif
        <div class="panel-head"><h2 class="panel-title">{{ $type->exists ? 'Ubah jenis sensor' : 'Jenis sensor baru' }}</h2>
            @if ($used)<span class="text-xs text-zinc-500">Dipakai {{ $used }} sensor. Perubahan hanya berlaku untuk sensor yang ditambahkan setelah ini.</span>@endif
        </div>
        <div class="panel-body grid gap-x-8 gap-y-6 lg:grid-cols-2">
            <section class="space-y-4">
                <div>
                    <x-input-label for="name" value="Nama" />
                    <x-text-input id="name" name="name" type="text" class="mt-1" :value="$v('name')" required maxlength="60" placeholder="Kelembapan ruang server" />
                    <x-input-error :messages="$errors->get('name')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="description" value="Keterangan" />
                    <textarea id="description" name="description" rows="2" maxlength="500" class="field mt-1" placeholder="Model sensor, cara pasang, dll.">{{ $v('description') }}</textarea>
                    <x-input-error :messages="$errors->get('description')" class="mt-1" />
                </div>
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Driver firmware</p>
                    <p class="hint">Cara papan membaca sensor ini. Hanya driver yang sudah ada di firmware.</p>
                </div>
                <div class="space-y-2">
                    @foreach (\App\Models\SensorType::DRIVERS as $value => $label)
                        <label class="flex cursor-pointer items-start gap-2 rounded border border-zinc-200 px-3 py-2" :class="driver === '{{ $value }}' ? 'border-azra-500 bg-azra-50' : ''">
                            <input type="radio" name="driver" value="{{ $value }}" x-model="driver" class="mt-0.5 border-zinc-300 text-azra-500 focus:ring-azra-500" @disabled($used && $type->driver !== $value)>
                            <span class="text-sm"><span class="font-medium text-zinc-800">{{ $label }}</span>
                                <span class="block text-xs text-zinc-500">{{ \App\Models\SensorType::DRIVER_HINTS[$value] }}@if (\App\Models\SensorType::DRIVER_FIRMWARE[$value] !== '2.0.0') Butuh firmware {{ \App\Models\SensorType::DRIVER_FIRMWARE[$value] }} atau lebih baru.@endif</span></span>
                        </label>
                    @endforeach
                    @if ($used)<p class="hint">Driver tidak dapat diubah karena jenis ini sudah dipakai perangkat.</p>@endif
                    <x-input-error :messages="$errors->get('driver')" class="mt-1" />
                </div>
            </section>

            <section class="space-y-4 border-t border-zinc-200 pt-6 lg:border-l lg:border-t-0 lg:pl-8 lg:pt-0">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Nilai awal sensor</p>
                    <p class="hint">Dipakai saat jenis ini dipilih di form perangkat; bisa disesuaikan per perangkat.</p>
                </div>

                <template x-if="driver !== 'digital'">
                    <div class="grid grid-cols-2 gap-4">
                        <label class="text-xs text-zinc-600">Satuan<input type="text" name="unit" value="{{ $v('unit') }}" maxlength="12" required class="field mt-1" placeholder="%RH, A, bar, ppm"></label>
                        <label class="text-xs text-zinc-600">Angka di belakang koma<select name="decimals" class="field mt-1 font-mono">
                            @foreach ([0, 1, 2, 3] as $d)<option value="{{ $d }}" @selected((int) $v('decimals') === $d)>{{ $d }}</option>@endforeach
                        </select></label>
                        @foreach (['unit', 'decimals'] as $k)@if ($err($k))<p class="col-span-2 text-xs text-red-600">{{ $err($k) }}</p>@endif @endforeach
                    </div>
                </template>

                <template x-if="driver === 'dht'">
                    <div class="space-y-1">
                        <label class="text-xs text-zinc-600">Nilai yang dibaca<select name="measure" class="field mt-1">
                            @foreach (\App\Models\SensorType::MEASURES as $value => $label)<option value="{{ $value }}" @selected($v('measure') === $value)>{{ $label }}</option>@endforeach
                        </select></label>
                        <p class="hint">Satu sensor AM2301/DHT22 memberi suhu dan kelembapan. Suhu dari DHT juga bisa memakai jenis suhu One-Wire (misalnya "Suhu"), jadi jenis ini biasanya untuk kelembapan.</p>
                        @if ($err('measure'))<p class="text-xs text-red-600">{{ $err('measure') }}</p>@endif
                    </div>
                </template>

                <template x-if="driver === 'analog'">
                    <div class="space-y-3">
                        <p class="hint">Kalibrasi linear: tegangan keluaran sensor pada nilai minimum dan maksimum (lihat datasheet). Bila keluaran sensor di atas ±3.1 V, pakai pembagi tegangan; faktor pembagi = tegangan sensor ÷ tegangan di pin (10 kΩ / 20 kΩ = 1.5).</p>
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                            <label class="text-xs text-zinc-600">V pada min<input type="number" step="0.01" name="v_min" value="{{ $v('v_min') }}" required class="{{ $field }}"></label>
                            <label class="text-xs text-zinc-600">V pada maks<input type="number" step="0.01" name="v_max" value="{{ $v('v_max') }}" required class="{{ $field }}"></label>
                            <label class="text-xs text-zinc-600">Faktor pembagi<input type="number" step="0.001" name="divider" value="{{ $v('divider') }}" required class="{{ $field }}"></label>
                            <label class="text-xs text-zinc-600">Nilai min<input type="number" step="any" name="min" value="{{ $v('min') }}" required class="{{ $field }}"></label>
                            <label class="text-xs text-zinc-600">Nilai maks<input type="number" step="any" name="max" value="{{ $v('max') }}" required class="{{ $field }}"></label>
                        </div>
                        @foreach (['v_min', 'v_max', 'divider', 'min', 'max'] as $k)@if ($err($k))<p class="text-xs text-red-600">{{ $err($k) }}</p>@endif @endforeach
                    </div>
                </template>

                <template x-if="driver !== 'digital'">
                    <div class="space-y-1">
                        <div class="grid grid-cols-2 gap-4">
                            <label class="text-xs text-zinc-600">ALARM di bawah<input type="number" step="any" name="rule_min" value="{{ $v('rule_min') }}" placeholder="—" class="{{ $field }}"></label>
                            <label class="text-xs text-zinc-600">ALARM di atas<input type="number" step="any" name="rule_max" value="{{ $v('rule_max') }}" placeholder="—" class="{{ $field }}"></label>
                        </div>
                        <p class="hint">Kosongkan bila tidak perlu alarm.</p>
                        @foreach (['rule_min', 'rule_max'] as $k)@if ($err($k))<p class="text-xs text-red-600">{{ $err($k) }}</p>@endif @endforeach
                    </div>
                </template>

                <template x-if="driver === 'digital'">
                    <div class="space-y-3">
                        <p class="hint">Contoh saklar pintu (reed) ke GND dengan pull-up: pintu tertutup = LOW, terbuka = HIGH → aktif HIGH, teks aktif "Terbuka". Sensor bocor modul biasanya aktif LOW.</p>
                        <div class="grid grid-cols-2 gap-4">
                            <label class="text-xs text-zinc-600">Teks saat aktif<input type="text" name="on_label" value="{{ $v('on_label') }}" maxlength="30" required class="field mt-1" placeholder="Terbuka, Bocor"></label>
                            <label class="text-xs text-zinc-600">Teks saat tidak aktif<input type="text" name="off_label" value="{{ $v('off_label') }}" maxlength="30" required class="field mt-1" placeholder="Tertutup, Kering"></label>
                            <label class="text-xs text-zinc-600">Aktif bila pin<select name="active_low" class="field mt-1 font-mono">
                                <option value="0" @selected(! $v('active_low'))>HIGH</option>
                                <option value="1" @selected((bool) $v('active_low'))>LOW</option>
                            </select></label>
                            <label class="text-xs text-zinc-600">Resistor<select name="pull" class="field mt-1">
                                @foreach (\App\Models\SensorType::PULLS as $value => $label)<option value="{{ $value }}" @selected($v('pull') === $value)>{{ $label }}</option>@endforeach
                            </select></label>
                            <label class="col-span-2 text-xs text-zinc-600">ALARM<select name="alarm_when" class="field mt-1">
                                <option value="">Tidak pernah (hanya tampil)</option>
                                @foreach (\App\Models\SensorType::ALARM_WHEN as $value => $label)<option value="{{ $value }}" @selected($v('alarm_when') === $value)>{{ $label }}</option>@endforeach
                            </select></label>
                        </div>
                        @foreach (['on_label', 'off_label', 'active_low', 'pull', 'alarm_when'] as $k)@if ($err($k))<p class="text-xs text-red-600">{{ $err($k) }}</p>@endif @endforeach
                    </div>
                </template>

                <div class="space-y-3 border-t border-zinc-200 pt-4">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Tampilan</p>
                        <p class="hint">Cara sensor jenis ini ditampilkan di Dashboard dan halaman perangkat.</p>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach (\App\Models\SensorType::DISPLAYS as $value => $label)
                            <label x-show="(displays[driver] ?? []).includes('{{ $value }}')" class="flex cursor-pointer items-start gap-2 rounded border border-zinc-200 px-3 py-2" :class="display === '{{ $value }}' ? 'border-azra-500 bg-azra-50' : ''">
                                <input type="radio" name="display" value="{{ $value }}" x-model="display" class="mt-0.5 border-zinc-300 text-azra-500 focus:ring-azra-500">
                                <span class="text-sm"><span class="font-medium text-zinc-800">{{ $label }}</span>
                                    <span class="block text-xs text-zinc-500">{{ \App\Models\SensorType::DISPLAY_HINTS[$value] }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    @if ($err('display'))<p class="text-xs text-red-600">{{ $err('display') }}</p>@endif

                    <template x-if="driver !== 'digital' && display === 'gauge'">
                        <div class="space-y-1">
                            <div class="grid grid-cols-2 gap-4">
                                <label class="text-xs text-zinc-600">Rentang min<input type="number" step="any" name="range_min" value="{{ $v('range_min') }}" placeholder="otomatis" class="{{ $field }}"></label>
                                <label class="text-xs text-zinc-600">Rentang maks<input type="number" step="any" name="range_max" value="{{ $v('range_max') }}" placeholder="otomatis" class="{{ $field }}"></label>
                            </div>
                            <p class="hint">Ujung skala gauge. Kosongkan untuk otomatis: rentang kalibrasi (analog), atau dari batas ALARM. Zona kuning = 10% rentang sebelum batas ALARM.</p>
                            @foreach (['range_min', 'range_max'] as $k)@if ($err($k))<p class="text-xs text-red-600">{{ $err($k) }}</p>@endif @endforeach
                        </div>
                    </template>
                </div>
            </section>
        </div>
        <div class="flex justify-end gap-2 border-t border-zinc-200 px-4 py-3">
            <a href="{{ route('sensor-types.index') }}" class="btn-secondary">Batal</a>
            <button type="submit" class="btn-primary">{{ $type->exists ? 'Simpan perubahan' : 'Tambah jenis sensor' }}</button>
        </div>
    </form>
</x-app-layout>
