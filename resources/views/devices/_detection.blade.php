{{-- What the board found by itself, and "Deteksi ulang". Needs $detection
     (App\Support\SensorDetection), $detectionUrl (JSON: seen_at, signature,
     summary), $reportedAt (time of that report) and $firmware. The board
     reports every 30 s; "Deteksi ulang" waits for its next report and offers
     to load the form again when the sensors found differ. --}}
@php
    $onewirePin = (int) old('onewire_pin', $form['onewire_pin'] ?? 4);
    $dhtPins = collect($detection->dhtScan)->map(fn ($p) => 'GPIO'.$p)->join(', ', ' atau ');
@endphp
<div id="sensor-detection" class="rounded border border-zinc-200 bg-zinc-50 px-3 py-2.5 text-sm"
     x-data="sensorDetection({ url: @js($detectionUrl), signature: @js($detection->signature()), seenAt: @js($reportedAt?->toIso8601String()), auto: @js(! $detection->reported) })">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0 flex-1 space-y-1">
            <p x-show="state === 'waiting'" x-cloak class="flex items-center gap-2 font-medium text-azra-700">
                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3"/></svg>
                Mendeteksi sensor… menunggu laporan berikutnya dari papan (paling lama ±30 detik).
            </p>
            <div x-show="state !== 'waiting'">
                @if (! $detection->reported)
                    <p class="font-medium text-zinc-700">Belum ada laporan sensor dari papan.</p>
                @elseif ($detection->isEmpty())
                    <p class="font-medium text-amber-800">Tidak ada sensor terdeteksi.</p>
                    <p class="hint">Periksa kabel sensor: DS18B20 ke GPIO{{ $onewirePin }} (pin One-Wire){{ $detection->dhtSupported ? ', AM2301/DHT22 ke '.$dhtPins : '' }}, lalu klik Deteksi ulang. Sensor analog dan digital (on/off) tidak bisa dideteksi; tambahkan manual di Pengaturan tambahan.</p>
                @else
                    <p><span class="font-medium text-zinc-900">Ditemukan:</span> <span data-detected-summary>{{ $detection->summary() }}</span></p>
                @endif
                @if ($reportedAt)<p class="text-[0.6875rem] text-zinc-500">Laporan papan pukul {{ $reportedAt->inDisplayTz()->format('H:i:s') }}. Sensor analog dan digital tidak dideteksi otomatis.</p>@endif
            </div>
            <p x-show="state === 'same'" x-cloak class="text-xs text-emerald-700">Selesai: papan melaporkan sensor yang sama.</p>
            <p x-show="state === 'changed'" x-cloak class="text-xs text-amber-800">Hasil baru: <b x-text="summary || 'tidak ada sensor'"></b>.
                <button type="button" class="font-medium text-azra-600 underline" @click="reload()">Muat hasil baru ke formulir</button></p>
            <p x-show="state === 'timeout'" x-cloak class="text-xs text-red-600">Papan belum melapor lagi. Pastikan papan menyala dan tersambung, lalu coba lagi.</p>
            <p x-show="state === 'gone'" x-cloak class="text-xs text-red-600">Papan ini sudah tidak ada di daftar menunggu.</p>
            @if ($detection->reported && ! $detection->dhtSupported)
                <p class="text-xs text-amber-800">Firmware papan ini ({{ $firmware ?: 'lama' }}) belum mencari sensor AM2301/DHT22. Perbarui ke firmware 2.4.0 lewat Pasang via USB.</p>
            @endif
        </div>
        <button type="button" class="btn-secondary shrink-0" @click="start()" :disabled="state === 'waiting'">Deteksi ulang</button>
    </div>
</div>

@once
<script>
    // "Deteksi ulang": waits for the board's next sensor report (it reports
    // every 30 s) by polling the latest report the server has.
    function sensorDetection({ url, signature, seenAt, auto }) {
        return {
            state: 'idle', summary: '', timer: null,
            init() { if (auto) this.start(); },
            start() {
                const base = seenAt;
                const started = Date.now();
                this.state = 'waiting';
                clearInterval(this.timer);
                this.timer = setInterval(async () => {
                    if (Date.now() - started > 75000) { clearInterval(this.timer); this.state = 'timeout'; return; }
                    try {
                        const res = await fetch(url, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(10000) });
                        if (res.status === 404) { clearInterval(this.timer); this.state = 'gone'; return; }
                        if (!res.ok) return;
                        const data = await res.json();
                        if (!data.seen_at || data.seen_at === base) return;
                        clearInterval(this.timer);
                        seenAt = data.seen_at;
                        this.summary = data.summary;
                        this.state = data.signature === signature ? 'same' : 'changed';
                    } catch (e) { /* try again on the next tick */ }
                }, 3000);
            },
            // Loads the form again with the new sensors; the name typed so far comes along.
            reload() {
                const target = new URL(window.location.href);
                const name = document.getElementById('name');
                if (name && name.value) target.searchParams.set('name', name.value);
                window.location.assign(target.toString());
            },
        };
    }
</script>
@endonce
