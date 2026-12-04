<div class="grid gap-4 md:grid-cols-2">
    <div>
        <x-input-label for="identifier" value="ID perangkat" />
        <x-text-input id="identifier" name="identifier" type="text" class="mt-1 font-mono" :value="old('identifier', $device->identifier)" required maxlength="100" placeholder="AC-SERVER-01" />
        <p class="hint">Unik. Huruf, angka, tanda hubung (-) atau garis bawah (_).</p>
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
    <div class="md:col-span-2">
        <x-input-label for="description" value="Deskripsi" />
        <textarea id="description" name="description" rows="3" maxlength="2000" class="field mt-1">{{ old('description', $device->description) }}</textarea>
        <x-input-error :messages="$errors->get('description')" class="mt-1" />
    </div>
    <div class="md:col-span-2">
        <label class="inline-flex items-start gap-2">
            <input type="checkbox" name="is_enabled" value="1" @checked(old('is_enabled', $device->exists ? $device->is_enabled : true)) class="mt-0.5 rounded-sm border-zinc-300 text-teal-700 focus:ring-teal-600">
            <span class="text-sm"><span class="font-medium text-zinc-800">Aktif</span><span class="block text-xs text-zinc-500">Perangkat nonaktif tidak dapat mengirim data.</span></span>
        </label>
        <x-input-error :messages="$errors->get('is_enabled')" class="mt-1" />
    </div>
</div>
