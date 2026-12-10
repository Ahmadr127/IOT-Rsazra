<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a><span class="text-zinc-300">/</span><a href="{{ route('devices.show', $device) }}" class="text-zinc-500 hover:text-zinc-900">{{ $device->name }}</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">Ubah</h1></div>
    </x-slot>
    @if (session('status') === 'device-adopted-needs-setup')
        <div class="notice-warn mb-4">Papan berhasil didaftarkan. Periksa daftar sensor di bawah (sesuai sensor yang ditemukan papan ini), lalu simpan agar perangkat mulai mengirim pembacaan.</div>
    @endif
    <form method="POST" action="{{ route('devices.update', $device) }}" class="panel">
        @csrf
        @method('PUT')
        <div class="panel-head"><h2 class="panel-title">Informasi perangkat</h2>
            @if ($device->adoption_claim !== null)
                {{-- Registered, but the board has not logged in yet: what is listed came from its lobby hello. --}}
                <span class="text-[0.6875rem] text-amber-700">papan belum tersambung sejak didaftarkan{{ $device->hardware_at ? '; daftar sensor dari kabar terakhirnya '.$device->hardware_at->inDisplayTz()->format('d/m H:i:s') : '' }}</span>
            @elseif ($device->hardware_at)<span class="font-mono text-[0.6875rem] text-zinc-500">sensor dilaporkan papan {{ $device->hardware_at->inDisplayTz()->format('d/m H:i:s') }}</span>@endif
        </div>
        <div class="panel-body">@include('devices._form')</div>
        <div class="flex justify-end gap-2 border-t border-zinc-200 px-4 py-3">
            <a href="{{ route('devices.show', $device) }}" class="btn-secondary">Batal</a>
            <button type="submit" class="btn-primary">Simpan perubahan</button>
        </div>
    </form>
</x-app-layout>
