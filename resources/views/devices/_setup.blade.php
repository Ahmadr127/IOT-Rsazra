@php
    $settings = app(\App\Services\Settings::class);
    $host = $settings->get('broker_host') ?: strtolower(gethostname()).'.local';
    $rows = [
        'ID perangkat' => $device->identifier,
        'Token' => $token,
        'Alamat server' => $host,
        'Port' => (string) $settings->get('broker_port'),
    ];
@endphp
<section class="panel border-amber-300" x-data="{ copied: '' }">
    <div class="panel-head bg-amber-50">
        <h2 class="panel-title text-amber-900">Pemasangan perangkat · token hanya tampil sekali</h2>
    </div>
    <div class="grid gap-6 p-4 lg:grid-cols-2">
        <ol class="list-decimal space-y-2 pl-5 text-sm text-zinc-700">
            <li>Nyalakan ESP32. Bila belum pernah diatur, atau tombol <b>BOOT</b> ditahan saat menyala, perangkat membuka Wi-Fi <code class="font-mono">AZRA-SETUP</code>.</li>
            <li>Sambungkan HP atau laptop ke Wi-Fi <code class="font-mono">AZRA-SETUP</code>. Halaman pengaturan terbuka sendiri; bila tidak, buka <code class="font-mono">http://192.168.4.1</code>.</li>
            <li>Pilih Wi-Fi ruangan dan isi kata sandinya, lalu salin nilai di samping ke kolom yang sama.</li>
            <li>Simpan. Perangkat tersambung, lalu status di halaman ini berubah menjadi <span class="status status-online">ONLINE</span>.</li>
        </ol>
        <dl class="divide-y divide-zinc-100 rounded border border-zinc-200 text-sm">
            @foreach ($rows as $label => $value)
                <div class="flex items-center gap-3 px-3 py-2">
                    <dt class="w-28 shrink-0 text-xs text-zinc-500">{{ $label }}</dt>
                    <dd class="min-w-0 flex-1 break-all font-mono text-xs text-zinc-900">{{ $value }}</dd>
                    <button type="button" class="text-xs text-azra-500 hover:underline" @click="navigator.clipboard.writeText(@js($value)); copied = @js($label); setTimeout(() => copied = '', 1500)" x-text="copied === @js($label) ? 'Tersalin' : 'Salin'">Salin</button>
                </div>
            @endforeach
        </dl>
    </div>
</section>
