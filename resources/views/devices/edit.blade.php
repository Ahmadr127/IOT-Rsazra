<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a><span class="text-zinc-300">/</span><a href="{{ route('devices.show', $device) }}" class="font-mono text-zinc-500 hover:text-zinc-900">{{ $device->identifier }}</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">Ubah</h1></div>
    </x-slot>
    <form method="POST" action="{{ route('devices.update', $device) }}" class="panel max-w-3xl">
        @csrf
        @method('PUT')
        <div class="panel-head"><h2 class="panel-title">Informasi perangkat</h2></div>
        <div class="panel-body">@include('devices._form')</div>
        <div class="flex justify-end gap-2 border-t border-zinc-200 px-4 py-3">
            <a href="{{ route('devices.show', $device) }}" class="btn-secondary">Batal</a>
            <button type="submit" class="btn-primary">Simpan perubahan</button>
        </div>
    </form>
</x-app-layout>
