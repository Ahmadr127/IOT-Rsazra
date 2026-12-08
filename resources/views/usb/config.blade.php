<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">agent.json untuk {{ $agent->name }}</h1>
    </x-slot>

    <div class="max-w-3xl space-y-4">
        <div class="notice-warn">Berisi token agent dan hanya ditampilkan <b>sekali</b>. Simpan sekarang. Bila hilang, pakai "Ganti token".</div>

        <ol class="list-decimal space-y-1 pl-5 text-sm text-zinc-700">
            <li>Unduh file ini dan taruh di folder yang sama dengan <code class="font-mono">azra-usb-agent.exe</code> dan <code class="font-mono">esptool.exe</code> di PC tempat ESP dicolok.</li>
            <li>Bila agent berjalan di PC lain (bukan PC server), ubah <code class="font-mono">broker_host</code> dan <code class="font-mono">website_url</code> ke alamat PC server.</li>
            <li>Jalankan <code class="font-mono">azra-usb-agent.exe</code>. Agent muncul ONLINE di halaman Pasang via USB.</li>
        </ol>

        <textarea id="agent-json" readonly rows="10" class="field font-mono text-xs">{{ $config }}</textarea>

        <div class="flex gap-2">
            <button type="button" id="agent-download" class="btn-primary">Unduh agent.json</button>
            <a href="{{ route('usb.index') }}" class="btn-secondary">Selesai</a>
        </div>
    </div>

    <script>
        document.getElementById('agent-download').addEventListener('click', () => {
            const blob = new Blob([document.getElementById('agent-json').value], { type: 'application/json' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = 'agent.json';
            link.click();
            URL.revokeObjectURL(link.href);
        });
    </script>
</x-app-layout>
