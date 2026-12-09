<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">agent.json untuk {{ $agent->name }}</h1>
    </x-slot>

    <div class="max-w-3xl space-y-4">
        <div class="notice-warn">Berisi token agent dan hanya ditampilkan <b>sekali</b>. Simpan sekarang. Bila hilang, pakai "Ganti token".</div>

        <div class="notice-ok">File akan otomatis diambil oleh agent di PC ini — tidak perlu dipindahkan.</div>

        <ol class="list-decimal space-y-1 pl-5 text-sm text-zinc-700">
            <li>Klik <b>Unduh</b> di browser pada PC tempat ESP dicolok. File <code class="font-mono">{{ $filename }}</code> masuk ke folder Downloads.</li>
            <li>Agent (dipasang sekali dengan klik dua kali <code class="font-mono">azra-usb-agent.exe</code>, sebelum atau sesudah mengunduh) mengambil file itu dalam beberapa detik, menyimpannya, lalu menghapusnya dari Downloads. Agent muncul ONLINE di halaman Pasang via USB.</li>
            <li>Bila agent berjalan di PC lain (bukan PC server), ubah <code class="font-mono">broker_host</code> dan <code class="font-mono">website_url</code> ke alamat PC server sebelum mengunduh.</li>
        </ol>

        <textarea id="agent-json" rows="10" class="field font-mono text-xs">{{ $config }}</textarea>

        <div class="flex gap-2">
            <button type="button" id="agent-download" class="btn-primary">Unduh {{ $filename }}</button>
            <a href="{{ route('usb.index') }}" class="btn-secondary">Selesai</a>
        </div>
    </div>

    <script>
        document.getElementById('agent-download').addEventListener('click', () => {
            const blob = new Blob([document.getElementById('agent-json').value], { type: 'application/json' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = @json($filename);
            link.click();
            URL.revokeObjectURL(link.href);
        });
    </script>
</x-app-layout>
