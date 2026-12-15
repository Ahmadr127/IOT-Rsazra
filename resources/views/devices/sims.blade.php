<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a><span class="text-zinc-300">/</span><a href="{{ route('devices.show', $device) }}" class="text-zinc-500 hover:text-zinc-900">{{ $device->name }}</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">Akun SIMS</h1></div>
    </x-slot>

    <div class="max-w-3xl space-y-4">
        @unless ($globallyEnabled)
            <div class="notice-warn">Integrasi SIMS belum dinyalakan atau alamat SIMS masih kosong di <a href="{{ route('settings.edit') }}#sims-settings" class="underline">Pengaturan sistem</a>. Akun bisa disimpan sekarang; papan baru mengirim setelah integrasi dinyalakan.</div>
        @endunless

        <form method="POST" action="{{ route('devices.sims.update', $device) }}" class="panel">
            @csrf
            @method('PUT')
            <div class="panel-head"><h2 class="panel-title">Akun SIMS perangkat ini</h2></div>
            <div class="panel-body space-y-4">
                <label class="flex items-center gap-2 text-sm text-zinc-700">
                    <input type="hidden" name="sims_enabled" value="0">
                    <input type="checkbox" name="sims_enabled" value="1" class="rounded border-zinc-300" @checked(old('sims_enabled', $firstSetup ? true : $device->sims_enabled))>
                    Kirim data perangkat ini ke SIMS
                </label>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="sims_username" class="label">Username SIMS</label>
                        <input id="sims_username" name="sims_username" type="text" maxlength="100" autocomplete="off" value="{{ old('sims_username', $device->sims_username) }}" class="field mt-1 font-mono">
                        @error('sims_username')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sims_password" class="label">Kata sandi SIMS</label>
                        <input id="sims_password" name="sims_password" type="password" maxlength="120" autocomplete="new-password" class="field mt-1"
                               placeholder="{{ filled($device->sims_password) ? 'Kosongkan bila tidak diganti' : '' }}">
                        @error('sims_password')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <p class="hint sm:col-span-2">Satu akun SIMS per papan (role Staff, unit lokasi ini). Kata sandi disimpan terenkripsi dan tidak ditampilkan lagi; papan menyimpannya sendiri dan login ke SIMS memakai nama perangkat <code class="font-mono">{{ $device->identifier }}</code>.</p>

                    <div>
                        <label for="sims_titik_pantau_id" class="label">ID titik pantau</label>
                        <input id="sims_titik_pantau_id" name="sims_titik_pantau_id" type="number" min="1" value="{{ old('sims_titik_pantau_id', $device->sims_titik_pantau_id) }}" class="field mt-1 font-mono">
                        @error('sims_titik_pantau_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="sims_lokasi_id" class="label">ID lokasi</label>
                        <input id="sims_lokasi_id" name="sims_lokasi_id" type="number" min="1" value="{{ old('sims_lokasi_id', $device->sims_lokasi_id) }}" class="field mt-1 font-mono">
                        @error('sims_lokasi_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div>
                    <p class="label">Sensor ke parameter SIMS</p>
                    <p class="hint">Isi <code class="font-mono">parameter_suhu_id</code> SIMS untuk tiap sensor yang dikirim: @foreach (\App\Services\SimsIntegration::KNOWN_PARAMETERS as $id => $p)<span class="font-mono">{{ $id }}</span> = {{ $p['name'] }} ({{ implode('/', $p['units']) }})@if (! $loop->last), @endif @endforeach. Kosong = tidak dikirim. SIMS punya satu nilai per parameter, jadi dari dua sensor suhu pilih satu yang mewakili ruangan.</p>
                    @error('parameters')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    <table class="table-ops mt-2">
                        <thead><tr><th>Sensor</th><th>Jenis</th><th>Parameter SIMS</th></tr></thead>
                        <tbody>
                            @forelse ($device->channels as $channel)
                                <tr>
                                    <td>{{ $channel->label }} <span class="font-mono text-[0.6875rem] text-zinc-400">{{ $channel->key }}</span></td>
                                    <td>{{ $channel->sensorType?->name ?? '—' }}@if ($channel->unit) <span class="text-zinc-400">({{ $channel->unit }})</span>@endif</td>
                                    <td>
                                        <input name="parameters[{{ $channel->id }}]" type="number" min="1" aria-label="Parameter SIMS untuk {{ $channel->label }}"
                                               value="{{ old('parameters.'.$channel->id, $suggested[$channel->id]) }}" class="field w-28 font-mono">
                                        @error('parameters.'.$channel->id)<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-zinc-500">Perangkat ini belum punya sensor.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="flex flex-wrap justify-end gap-2 border-t border-zinc-200 px-4 py-3">
                <a href="{{ route('devices.show', $device) }}" class="btn-secondary">Batal</a>
                <button type="submit" class="btn-primary">Simpan akun SIMS</button>
            </div>
        </form>

        @unless ($firstSetup)
            <form method="POST" action="{{ route('devices.sims.update', $device) }}" class="panel"
                  onsubmit="return confirm('Hapus akun SIMS dari perangkat ini? Papan berhenti mengirim ke SIMS dan menghapus login SIMS-nya.');">
                @csrf
                @method('PUT')
                <input type="hidden" name="remove" value="1">
                <div class="panel-body flex flex-wrap items-center justify-between gap-3 text-sm">
                    <p class="text-zinc-600">Hapus akun SIMS dan pemetaan sensor dari perangkat ini.</p>
                    <button type="submit" class="btn-danger">Hapus akun SIMS</button>
                </div>
            </form>
        @endunless
    </div>
</x-app-layout>
