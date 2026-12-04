<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('devices.index') }}" class="text-zinc-500 hover:text-zinc-900">Perangkat</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">Daftarkan perangkat</h1></div>
    </x-slot>
    <form method="POST" action="{{ route('devices.store') }}" class="panel max-w-3xl">
        @csrf
        <div class="panel-head"><h2 class="panel-title">Perangkat baru</h2></div>
        <div class="panel-body space-y-4">
            <p class="text-sm text-zinc-600">Setelah disimpan, halaman berikutnya menampilkan token dan langkah pemasangan perangkat. Token hanya ditampilkan sekali.</p>
            @include('devices._form')
        </div>
        <div class="flex justify-end gap-2 border-t border-zinc-200 px-4 py-3">
            <a href="{{ route('devices.index') }}" class="btn-secondary">Batal</a>
            <button type="submit" class="btn-primary">Simpan perangkat</button>
        </div>
    </form>
</x-app-layout>
