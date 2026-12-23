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
            <b>Pasang &amp; daftarkan</b> menulis firmware{{ $firmware ? ' '.$firmware['version'] : '' }} ke papan ESP32 lewat kabel USB, mengirim Wi-Fi dan alamat server, lalu langsung mendaftarkannya
            dengan nama, lokasi, dan sensor yang terdeteksi. Dengan <b>Pasang</b> saja, papan muncul di
            <a href="{{ route('devices.index') }}#pending-devices" class="text-azra-500 hover:underline">Perangkat baru menunggu</a> untuk didaftarkan sendiri.
            Tidak ada yang dipasang sebelum tombol diklik.
        </p>

        <label class="flex items-center gap-2 text-sm text-zinc-700">
            <input type="checkbox" id="usb-erase" class="rounded border-zinc-300 text-azra-500 focus:ring-azra-500">
            Hapus total flash dulu (untuk papan bekas)
        </label>

        @if (Auth::user()->hasPermission('users.manage'))
            @include('usb._browser')
        @else
            <p class="text-sm text-zinc-500">Memasang langsung dari browser hanya untuk admin, karena halaman ini lalu menerima kata sandi Wi-Fi.</p>
        @endif

        @include('usb._agents')

        <details class="panel" @if ($errors->has('name') || $agents->isNotEmpty()) open @endif>
            <summary class="panel-head cursor-pointer select-none"><span class="panel-title">Agent di PC lain (opsional)</span></summary>
            <p class="panel-body pb-0 text-xs text-zinc-500">
                Hanya bila papan tidak bisa dipasang dari browser: program kecil (agent) di PC tempat ESP dicolok yang mengerjakannya.
                @unless ($local) <b>{{ \App\Models\UsbAgent::LOCAL_NAME }}</b> tidak perlu file agent: @include('usb._local_hint') @endunless
            </p>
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

            // "Pasang & daftarkan" panels: opened by the row button, closed by Batal or Esc.
            // Every port has its own entry (open + typed name/location), keyed by panel id
            // (agent + port), so several panels can be filled at once. Opening, closing or
            // refreshing one row never touches another. Kept in sessionStorage: the other
            // panels survive the page reload after "Mulai pasang" / "Pasang" on one port.
            // An entry ends on Batal/Esc, when its own port sends a form, or when the
            // port leaves the list.
            const STORE = 'usb-install-panels';
            const panels = new Map();
            try {
                Object.entries(JSON.parse(sessionStorage.getItem(STORE) || '{}')).forEach(([id, entry]) => panels.set(id, entry));
            } catch (error) { /* broken entry: start empty */ }
            function save() {
                try { sessionStorage.setItem(STORE, JSON.stringify(Object.fromEntries(panels))); } catch (error) { /* storage full or off */ }
            }
            function fieldsOf(panel) {
                return [...panel.querySelectorAll('input[data-keep]')];
            }
            // Puts the remembered state onto the panels in `root` (the page, or a refreshed copy).
            function apply(root) {
                root.querySelectorAll('[data-install-panel]').forEach((panel) => {
                    let entry = panels.get(panel.id);
                    if (!entry && !panel.hidden) {
                        // Opened by the server (form sent back with an error): adopt its values.
                        entry = { open: true, values: Object.fromEntries(fieldsOf(panel).map((f) => [f.name, f.value])) };
                        panels.set(panel.id, entry);
                    }
                    panel.hidden = !entry?.open;
                    if (entry) fieldsOf(panel).forEach((field) => { if (typeof entry.values?.[field.name] === 'string') field.value = entry.values[field.name]; });
                    root.querySelectorAll(`[data-install-toggle="${CSS.escape(panel.id)}"]`).forEach((b) => b.setAttribute('aria-expanded', entry?.open ? 'true' : 'false'));
                });
                // A port that left the list takes its entry with it. While the port is still
                // there (even busy, without a panel) the entry waits for the panel to return.
                [...panels.keys()].forEach((id) => {
                    if (!root.querySelector(`[data-port-row="${CSS.escape(id)}"]`)) panels.delete(id);
                });
                save();
            }
            function setPanel(id, open) {
                const panel = document.getElementById(id);
                if (!panel) { panels.delete(id); save(); return; }
                if (open) {
                    panels.set(id, { open: true, values: panels.get(id)?.values ?? {} });
                } else {
                    panels.delete(id);
                    fieldsOf(panel).forEach((field) => { field.value = ''; });
                }
                save();
                apply(document);
                if (open) panel.querySelector('input[name="name"]')?.focus();
            }
            apply(document);
            document.addEventListener('input', (event) => {
                const field = event.target.closest?.('input[data-keep]');
                const panel = field?.closest('[data-install-panel]');
                if (!panel) return;
                const entry = panels.get(panel.id) ?? { open: true, values: {} };
                entry.values = { ...entry.values, [field.name]: field.value };
                panels.set(panel.id, entry);
                save();
            });
            document.addEventListener('click', (event) => {
                const toggle = event.target.closest('[data-install-toggle]');
                if (toggle) setPanel(toggle.dataset.installToggle, !panels.get(toggle.dataset.installToggle)?.open);
                const cancel = event.target.closest('[data-install-cancel]');
                if (cancel) setPanel(cancel.dataset.installCancel, false);
            });
            document.addEventListener('keydown', (event) => {
                const panel = event.key === 'Escape' && event.target.closest?.('[data-install-panel]');
                if (panel) setPanel(panel.id, false);
            });
            // Fields are checked before anything is sent; the server checks again.
            document.addEventListener('submit', (event) => {
                const panel = event.target.closest('[data-install-panel]');
                if (!panel) return;
                const empty = [...panel.querySelectorAll('input[required]')].find((f) => f.value.trim() === '');
                if (empty) { event.preventDefault(); empty.value = ''; empty.reportValidity(); }
            }, true);
            // A form really sent for a port (Mulai pasang, Pasang, Kirim setting) ends that
            // port's entry only; a refused "Mulai pasang" comes back filled from the server.
            document.addEventListener('submit', (event) => {
                if (event.defaultPrevented) return;
                const id = event.target.closest('[data-install-panel]')?.id ?? event.target.closest('[data-port-row]')?.dataset.portRow;
                if (id && panels.delete(id)) save();
            });

            // Fold-outs marked data-keep-open (the hidden registered boards per agent) come
            // back closed from the server on every refresh; their open state is kept here by
            // id, also across a reload (e.g. after reflashing a registered board).
            const OPEN_STORE = 'usb-open-details';
            let openDetails;
            try { openDetails = new Set(JSON.parse(sessionStorage.getItem(OPEN_STORE) || '[]')); } catch (error) { openDetails = new Set(); }
            function applyOpen(root) {
                root.querySelectorAll('details[data-keep-open][id]').forEach((el) => { el.open = openDetails.has(el.id); });
            }
            applyOpen(document);
            document.addEventListener('toggle', (event) => {
                const el = event.target;
                if (!(el instanceof HTMLDetailsElement) || !el.matches('[data-keep-open][id]') || !document.contains(el)) return;
                if (el.open) openDetails.add(el.id); else openDetails.delete(el.id);
                try { sessionStorage.setItem(OPEN_STORE, JSON.stringify([...openDetails])); } catch (error) { /* storage full or off */ }
            }, true);
            // No swap while a mouse button or finger is down: a click whose target is
            // replaced between press and release is lost.
            let pressing = false;
            document.addEventListener('pointerdown', () => { pressing = true; }, true);
            ['pointerup', 'pointercancel'].forEach((type) => document.addEventListener(type, () => { pressing = false; }, true));

            let busy = false;
            async function refresh() {
                if (busy || document.hidden || pressing) return;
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
                    // Every port's panel keeps its open state and typed values (see apply),
                    // the focused field keeps focus and caret.
                    const focused = document.activeElement;
                    const fresh = document.importNode(next, true);
                    apply(fresh);
                    applyOpen(fresh);
                    if (pressing) return;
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
