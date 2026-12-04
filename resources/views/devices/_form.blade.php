<div class="grid gap-x-8 gap-y-6 lg:grid-cols-2">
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
                    <x-text-input id="identifier" name="identifier" type="text" class="mt-1 font-mono" :value="old('identifier')" required maxlength="100" placeholder="AC-SERVER-01" />
                    <p class="hint">Unik. Huruf, angka, tanda hubung (-) atau garis bawah (_). Tidak dapat diubah setelah disimpan.</p>
                @endif
                <x-input-error :messages="$errors->get('identifier')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="name" value="Nama perangkat" />
                <x-text-input id="name" name="name" type="text" class="mt-1" :value="old('name', $device->name)" required maxlength="150" placeholder="Pemantau Suhu Ruang Server" />
                <x-input-error :messages="$errors->get('name')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="device_type" value="Jenis perangkat" />
                <x-text-input id="device_type" name="device_type" type="text" class="mt-1 font-mono" :value="old('device_type', $device->device_type ?: 'temperature_monitor')" required maxlength="100" />
                <p class="hint">Contoh: <code class="font-mono">temperature_monitor</code></p>
                <x-input-error :messages="$errors->get('device_type')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="location" value="Lokasi" />
                <x-text-input id="location" name="location" type="text" class="mt-1" :value="old('location', $device->location)" maxlength="150" placeholder="Ruang server" />
                <x-input-error :messages="$errors->get('location')" class="mt-1" />
            </div>
            <div class="sm:col-span-2">
                <x-input-label for="description" value="Deskripsi" />
                <textarea id="description" name="description" rows="3" maxlength="2000" class="field mt-1">{{ old('description', $device->description) }}</textarea>
                <x-input-error :messages="$errors->get('description')" class="mt-1" />
            </div>
            <div class="sm:col-span-2">
                <label class="inline-flex items-start gap-2">
                    <input type="checkbox" name="is_enabled" value="1" @checked(old('is_enabled', $device->exists ? $device->is_enabled : true)) class="mt-0.5 rounded-sm border-zinc-300 text-azra-500 focus:ring-azra-500">
                    <span class="text-sm"><span class="font-medium text-zinc-800">Aktif</span><span class="block text-xs text-zinc-500">Perangkat nonaktif tidak dapat mengirim data.</span></span>
                </label>
                <x-input-error :messages="$errors->get('is_enabled')" class="mt-1" />
            </div>
        </div>
    </section>
    <section class="space-y-4 border-t border-zinc-200 pt-6 lg:border-l lg:border-t-0 lg:pl-8 lg:pt-0">
        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-azra-700">Aturan deteksi perangkat ini</p>
            <p class="hint">Sesuaikan dengan penempatan perangkat. Server menilai setiap pembacaan dengan nilai ini.</p>
        </div>
        @php
            $ruleFields = [
                'temp_high' => ['Batas suhu inlet', '°C', '0.1', 'ALARM bila suhu inlet di atas nilai ini.'],
                'delta_min' => ['ΔT minimum', '°C', '0.1', 'ALARM bila inlet − outlet di bawah nilai ini (AC tidak mendinginkan).'],
                'confirm_seconds' => ['Konfirmasi ALARM', 'detik', '1', 'Kondisi abnormal harus bertahan selama ini.'],
                'clear_seconds' => ['Konfirmasi NORMAL', 'detik', '1', 'Kondisi normal harus bertahan selama ini.'],
                'online_timeout_seconds' => ['Batas offline', 'detik', '1', 'Dianggap offline bila tidak mengirim data selama ini.'],
            ];
            $currentRules = $device->exists ? $device->rules() : \App\Models\Device::STARTING_RULES;
        @endphp
        <div class="grid gap-4 sm:grid-cols-2">
            @foreach ($ruleFields as $key => [$label, $unit, $step, $hint])
                <div>
                    <x-input-label :for="$key" :value="$label" />
                    <div class="relative mt-1">
                        <input id="{{ $key }}" name="{{ $key }}" type="number" step="{{ $step }}" value="{{ old($key, $currentRules[$key]) }}" required class="field pr-14 font-mono tabular-nums">
                        <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-zinc-500">{{ $unit }}</span>
                    </div>
                    <p class="hint">{{ $hint }}</p>
                    <x-input-error :messages="$errors->get($key)" class="mt-1" />
                </div>
            @endforeach
        </div>
    </section>
</div>
