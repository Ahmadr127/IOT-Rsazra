{{-- Boards on the PC that has this page open, flashed by the browser itself (Web Serial).
     Filled in by resources/js/usb-browser/panel.js. Admins only, see UsbBrowserController.
     [hidden] has to win from the flex classes of the buttons, hence the variant on the section. --}}
<section id="usb-browser" class="panel [&_[hidden]]:hidden"
    data-identify-url="{{ route('usb.browser.identify') }}"
    data-start-url="{{ route('usb.browser.start') }}"
    data-diagnosis-url="{{ route('usb.browser.diagnosis') }}"
    data-firmware-url="{{ route('usb.browser.firmware') }}">
    <div class="panel-head">
        <h2 class="panel-title">USB di PC ini</h2>
        <button type="button" class="btn-primary" data-connect hidden>Hubungkan ESP</button>
    </div>
    <div class="panel-body space-y-3 text-sm text-zinc-600">
        <p data-loading>Memuat... Tulisan ini tidak hilang? Jalankan <code class="font-mono">npm run build</code> di server, lalu muat ulang dengan Ctrl+F5.</p>
        <p data-unsupported hidden>Browser ini tidak bisa memakai port USB. Buka halaman ini di <b>Chrome</b> atau <b>Edge</b> di laptop atau PC.</p>
        <div data-insecure hidden>
            <p>Browser hanya membuka port USB untuk alamat yang ditandai aman. Cukup sekali di PC ini:</p>
            <ol class="mt-2 list-decimal space-y-2 pl-5">
                <li>Buka tab baru, tempel alamat ini: <code class="break-all font-mono text-xs text-zinc-900" data-flag></code> <button type="button" class="text-xs font-medium text-azra-500 hover:underline" data-copy>Salin</button></li>
                <li>Isi kotaknya dengan <code class="break-all font-mono text-xs text-zinc-900" data-origin></code> <button type="button" class="text-xs font-medium text-azra-500 hover:underline" data-copy>Salin</button>, lalu pilih <b>Enabled</b>.</li>
                <li>Klik <b>Relaunch</b>, lalu buka halaman ini lagi.</li>
            </ol>
        </div>
        <p data-empty hidden>
            Belum ada papan. Colok ESP32 ke PC ini, klik <b>Hubungkan ESP</b>, lalu pilih port-nya.
            <span class="block text-xs text-zinc-500">Daftar port kosong? Ganti kabelnya (banyak kabel hanya untuk mengisi daya), atau pasang driver CP210x/CH340 di PC ini.</span>
        </p>
        <div data-boards class="space-y-3"></div>
    </div>

    <template data-card>
        <article class="rounded border border-zinc-200 p-3" data-board>
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <h3 class="text-sm font-semibold">ESP di PC ini <span class="ml-1 font-mono text-xs font-normal text-zinc-500" data-chip></span></h3>
                <span class="font-mono text-xs text-zinc-500" data-identity></span>
            </div>
            <p class="mt-1 text-zinc-700" data-kind hidden><span data-kind-text></span> <a class="text-azra-500 hover:underline" data-device hidden></a></p>
            <div class="mt-2" data-progress hidden>
                <p class="font-medium text-zinc-900" data-task hidden></p>
                <p class="text-zinc-600" data-progress-text aria-live="polite"></p>
                <span class="mt-1 block h-1.5 w-full max-w-md overflow-hidden rounded bg-zinc-200" data-track hidden><span class="block h-full bg-azra-500" data-bar></span></span>
                <p class="mt-1 text-xs text-zinc-500" data-stay hidden>Jangan cabut papan, dan biarkan tab ini terbuka di depan sampai selesai.</p>
            </div>
            <div data-steps></div>
            <p class="mt-2 text-emerald-700" data-done hidden>Selesai. Papan boleh dicabut dan dipasang di tempatnya.</p>
            <p class="mt-2 text-amber-700" data-problem role="status" hidden></p>
            <p class="mt-2 text-amber-700" data-late hidden>
                Belum muncul di server. Pastikan Wi-Fi <b data-ssid></b> menyala dan bisa menjangkau server <span class="font-mono">{{ app(\App\Services\Settings::class)->get('broker_host') }}</span>,
                atau perbaiki Wi-Fi perangkat baru di <a href="{{ route('settings.edit') }}" class="underline">Pengaturan sistem</a>, lalu klik <b>Kirim setting saja</b>.
            </p>
            <p class="mt-2 text-red-700" data-error role="alert" hidden></p>
            <details class="mt-1 text-xs text-zinc-500" data-log hidden>
                <summary class="cursor-pointer hover:text-zinc-900">Rincian teknis</summary>
                <pre class="mt-1 max-h-48 overflow-auto rounded bg-zinc-50 p-2 font-mono" data-log-text></pre>
            </details>
            <form class="mt-3 flex flex-wrap items-end gap-3" data-form hidden>
                <label class="min-w-[12rem] flex-1 text-xs text-zinc-600">Nama perangkat <x-required />
                    <input name="name" type="text" maxlength="150" required class="field mt-1 py-1 text-sm" placeholder="AC Ruang Server Lt. 2">
                </label>
                <label class="min-w-[12rem] flex-1 text-xs text-zinc-600">Lokasi <x-required />
                    <input name="location" type="text" maxlength="150" required class="field mt-1 py-1 text-sm" placeholder="Ruang server Lt. 2">
                </label>
                <button type="submit" class="btn-primary whitespace-nowrap" data-submit disabled>Pasang &amp; daftarkan</button>
                <p class="w-full text-xs text-zinc-500">Pasang minimal satu sensor ke papan dulu: sensor dikenali otomatis, dan tanpa sensor pendaftaran dibatalkan.</p>
            </form>
            <div class="mt-3 flex flex-wrap items-center gap-4 text-xs text-zinc-600" data-actions hidden>
                <a class="btn-primary" data-register hidden>Daftarkan</a>
                <button type="button" class="btn-secondary" data-reinstall hidden>Pasang ulang</button>
                <button type="button" class="hover:text-zinc-900" data-install hidden title="Firmware, Wi-Fi dan alamat server; pendaftaran dilakukan sendiri nanti">Pasang saja</button>
                <button type="button" class="hover:text-zinc-900" data-provision hidden title="Wi-Fi, alamat server dan kata sandi lobby saja, tanpa menulis firmware">Kirim setting saja</button>
                <button type="button" class="hover:text-zinc-900" data-check>Periksa lagi</button>
            </div>
        </article>
    </template>
</section>
