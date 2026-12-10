<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Pasang via USB</h1>
    </x-slot>

    <div class="space-y-4">
        @if (session('status'))
            <div class="notice-ok">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="notice-err">{{ session('error') }}</div>
        @endif
        @if ($settingsError)
            <div class="notice-warn">{{ $settingsError }} <a href="{{ route('settings.edit') }}" class="font-medium underline">Buka Pengaturan sistem</a></div>
        @endif
        @if (! $firmware)
            <div class="notice-warn">Belum ada firmware untuk dipasang. Di folder firmware jalankan <code class="font-mono">tools\build-generic.ps1</code>, lalu di folder website <code class="font-mono">php artisan firmware:publish "&lt;file .bin&gt;" --fw=2.2.0</code>.</div>
        @endif

        <p class="text-sm text-zinc-600">
            Colok papan ESP32 ke port USB mana saja di PC server ini (yang menjalankan website, dengan <code class="font-mono">php artisan usb:watch</code>). Papan muncul di bawah dalam beberapa detik.
            <b>Pasang</b> menulis firmware{{ $firmware ? ' '.$firmware['version'] : '' }} lalu mengirim Wi-Fi dan alamat server lewat kabel; setelah restart papan muncul di
            <a href="{{ route('devices.index') }}#pending-devices" class="text-azra-500 hover:underline">Perangkat baru menunggu</a> untuk didaftarkan.
            <b>Pasang &amp; daftarkan</b> melakukan semuanya sekaligus: isi nama perangkat, klik, dan papan langsung didaftarkan dengan sensor yang terdeteksi.
            Tidak ada yang dipasang sebelum tombol diklik.
        </p>

        <label class="flex items-center gap-2 text-sm text-zinc-700">
            <input type="checkbox" id="usb-erase" class="rounded border-zinc-300 text-azra-500 focus:ring-azra-500">
            Hapus total flash dulu (untuk papan bekas)
        </label>

        @include('usb._agents')

        <details class="panel" @if ($errors->has('name') || $agents->isNotEmpty()) open @endif>
            <summary class="panel-head cursor-pointer select-none"><span class="panel-title">Agent di PC lain (opsional)</span></summary>
            <p class="panel-body pb-0 text-xs text-zinc-500">Hanya bila ESP dicolok ke PC lain, bukan PC server ini. Untuk PC server ini tidak perlu membuat agent.</p>
            <form method="POST" action="{{ route('usb.agents.store') }}" class="panel-body flex flex-wrap items-end gap-3">
                @csrf
                <div class="min-w-[16rem] flex-1">
                    <label for="agent-name" class="label">Nama PC</label>
                    <input id="agent-name" name="name" type="text" value="{{ old('name') }}" class="field mt-1" placeholder="PC ruang server" required maxlength="80">
                    @error('name')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="btn-primary">Buat agent</button>
            </form>
            <p class="panel-body pt-0 text-xs text-zinc-500">Menghasilkan file agent untuk PC tempat ESP dicolok. Unduh dari browser di PC itu: agent mengambilnya otomatis dari folder Downloads, tidak perlu dipindahkan.</p>
        </details>
    </div>

    <script>
        (() => {
            const erase = document.getElementById('usb-erase');
            // The erase checkbox sits outside the refreshed list; copy it into the form being sent.
            document.addEventListener('submit', (event) => {
                const field = event.target.querySelector('input[name="erase"]');
                if (field) field.value = erase.checked ? '1' : '0';
            });

            let busy = false;
            async function refresh() {
                if (busy || document.hidden) return;
                busy = true;
                try {
                    const response = await fetch(window.location.href, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Live-Refresh': '1', 'Accept': 'text/html' },
                        credentials: 'same-origin',
                        cache: 'no-store',
                    });
                    if (!response.ok || response.redirected) return;
                    const next = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('usb-agents');
                    const current = document.getElementById('usb-agents');
                    if (!next || !current) return;
                    // Names typed into "Pasang & daftarkan" survive the swap, focus and caret included.
                    const focused = document.activeElement;
                    current.querySelectorAll('input[data-keep]').forEach((field) => {
                        const twin = next.querySelector('#' + CSS.escape(field.id));
                        if (twin && field.value !== '') twin.value = field.value;
                    });
                    const fresh = document.importNode(next, true);
                    current.replaceWith(fresh);
                    if (focused && focused.matches('input[data-keep]') && current.contains(focused)) {
                        const twin = document.getElementById(focused.id);
                        if (twin) {
                            twin.focus();
                            try { twin.setSelectionRange(focused.selectionStart, focused.selectionEnd); } catch (error) { /* not a text field */ }
                        }
                    }
                } catch (error) {
                    // Server briefly unreachable; try again on the next tick.
                } finally {
                    busy = false;
                }
            }
            setInterval(refresh, 2000);
        })();
    </script>
</x-app-layout>
