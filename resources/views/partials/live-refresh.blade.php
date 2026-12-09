{{-- Live page updates. A WebSocket message from Reverb ("device.updated" on the
     private "devices" channel) either fills a new reading into the page or
     triggers a re-fetch of this page, and the listed elements are swapped in
     place. Messages about devices not shown on the page are ignored.
     While the WebSocket is down the page polls every 15 s. While it is up, the
     page only re-fetches when a device shown as ONLINE has been silent longer
     than the silence window, so a device timing out to OFFLINE still shows.
     Usage: @include('partials.live-refresh', ['ids' => [...]])
     Options: 'only' => [identifiers] limits messages to those devices (default:
     any device on the page plus events from others, which change summaries).
     Changes in the adoption lobby only reload a page that shows #pending-devices.
     Pages can listen for "live-refresh:swapped" to re-initialise widgets. --}}
{{-- type="module": runs after the app bundle (resources/js/bootstrap.js), which provides window.Pusher. --}}
<script type="module">
    (() => {
        const ids = @json($ids);
        const only = @json($only ?? null);
        const fallbackMs = {{ (int) ($fallbackMs ?? 15000) }};
        const silenceMs = {{ (int) ($silenceMs ?? 60000) }};
        let connected = false;
        let everConnected = false;
        // Values on a freshly loaded page count as just heard.
        const lastHeard = new Map();
        document.querySelectorAll('[data-live]').forEach((el) => lastHeard.set(el.dataset.live, Date.now()));
        let busy = false;
        let again = false;

        // A change that arrives while the tab is hidden is fetched when the
        // tab is shown again, so the page never keeps buttons for rows that
        // are gone (a lobby entry deleted meanwhile gave a 404 on "Abaikan").
        let missed = false;
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && missed) refresh();
        });
        // Back/forward cache: a page restored from memory may be minutes old.
        window.addEventListener('pageshow', (event) => { if (event.persisted) refresh(); });

        async function refresh() {
            if (document.hidden) { missed = true; return; }
            missed = false;
            if (busy) { again = true; return; }
            busy = true;
            try {
                const response = await fetch(window.location.href, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Live-Refresh': '1', 'Accept': 'text/html' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                    // A stalled server must not block every later refresh (busy stays true until this ends).
                    signal: AbortSignal.timeout(10000),
                });
                // A redirect here usually means the session expired; leave the page as is.
                if (!response.ok || response.redirected) return;
                const next = new DOMParser().parseFromString(await response.text(), 'text/html');
                document.dispatchEvent(new CustomEvent('live-refresh:before-swap'));
                for (const id of ids) {
                    const current = document.getElementById(id);
                    const incoming = next.getElementById(id);
                    if (current && incoming) current.replaceWith(document.importNode(incoming, true));
                }
                document.dispatchEvent(new CustomEvent('live-refresh:swapped'));
            } catch (error) {
                // Server briefly unreachable; the next message or poll retries.
            } finally {
                busy = false;
                if (again) { again = false; refresh(); }
            }
        }

        function format(value, style, el) {
            if (value === null || value === undefined) return '—';
            if (style === 'digital') return value >= 0.5 ? el.dataset.on : el.dataset.off;
            if (/^[0-3]$/.test(style ?? '')) return value.toFixed(+style);
            if (style === '1') return value.toFixed(1);
            if (style === '2') return value.toFixed(2);
            if (style === 'signed1') return (value >= 0 ? '+' : '') + value.toFixed(1);
            if (style === '2c') return value.toFixed(2) + ' °C';
            if (style === 'datetime') return window.formatViewerTime(value, 'datetime');
            return String(value);
        }

        // Fills a live reading into the page without a request to the server.
        // Returns false when the page needs a full refresh instead (a state or
        // online change, which also changes colours).
        function applyReading({ identifier, live }) {
            const fields = document.querySelectorAll(`[data-live="${CSS.escape(identifier)}"]`);
            if (fields.length === 0) return false;
            for (const el of fields) {
                const field = el.dataset.field;
                if (field === 'online' && el.textContent.trim().toUpperCase() !== 'ONLINE') return false;
                // Kondisi ruangan (x-device.condition): data-state is the current state, or
                // "last"/"none" while the device is not online ("" = online, no condition yet). Any difference means the
                // server draws it anew (solid badge vs "Terakhir: ...").
                if (field === 'state' && el.dataset.state !== (live.state ?? '')) return false;
            }
            for (const el of fields) {
                const field = el.dataset.field;
                if (field in live && field !== 'state') el.textContent = format(live[field], el.dataset.format, el);
            }
            document.dispatchEvent(new CustomEvent('live-refresh:reading', { detail: { identifier, live } }));
            return true;
        }

        function onPage(identifier) {
            return document.querySelector(`[data-live="${CSS.escape(identifier)}"]`) !== null;
        }

        // True when a device shown as ONLINE has sent nothing for silenceMs.
        function someoneSilent() {
            const now = Date.now();
            for (const el of document.querySelectorAll('[data-live][data-field="online"]')) {
                if (el.textContent.trim().toUpperCase() !== 'ONLINE') continue;
                const heard = lastHeard.get(el.dataset.live) ?? 0;
                if (now - heard > silenceMs) return true;
            }
            return false;
        }

        setInterval(() => {
            if (!connected || someoneSilent()) refresh();
        }, fallbackMs);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });

        if (window.Pusher) {
            const pusher = new Pusher(@json(config('broadcasting.connections.reverb.key')), {
                cluster: 'mt1',
                wsHost: window.location.hostname,
                wsPort: {{ (int) config('broadcasting.connections.reverb.options.port', 8080) }},
                forceTLS: false,
                enabledTransports: ['ws'],
                channelAuthorization: {
                    endpoint: '/broadcasting/auth',
                    transport: 'ajax',
                    headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                },
            });
            pusher.subscribe('private-devices').bind('device.updated', (message) => {
                const identifier = message.identifier;
                if (message.kind === 'lobby') {
                    if (document.getElementById('pending-devices')) refresh();
                    return;
                }
                if (only && !only.includes(identifier)) return;
                lastHeard.set(identifier, Date.now());
                if (message.kind === 'reading') {
                    // A reading only matters to the page if that device is on it.
                    if (!onPage(identifier)) return;
                    if (message.live && applyReading(message)) return;
                } else if (!onPage(identifier) && only) {
                    return;
                }
                refresh();
            });
            pusher.connection.bind('state_change', ({ current }) => {
                const wasConnected = connected;
                connected = current === 'connected';
                document.documentElement.dataset.live = connected ? 'websocket' : 'polling';
                // After a reconnect, messages sent while down were missed: catch up once.
                if (connected && !wasConnected) {
                    const now = Date.now();
                    document.querySelectorAll('[data-live]').forEach((el) => lastHeard.set(el.dataset.live, now));
                    if (everConnected) refresh();
                    everConnected = true;
                }
            });
        }
    })();
</script>
