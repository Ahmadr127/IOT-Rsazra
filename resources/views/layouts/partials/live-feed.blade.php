{{-- Live updates without a WebSocket: one poller per page asks GET /live
     (App\Services\LiveFeed) for changes since the last answer, over the normal
     website port. Shared by the live page updates (partials/live-refresh) and
     the ALARM banner (partials/alarm-alert).
       window.azraLive.onMessage(fn)  fn({identifier, kind, live})
       window.azraLive.onState(fn)    fn(connected, resync): connected = the
         feed answers; resync = messages were missed (feed was unreachable, the
         page fell far behind), so re-fetch what is shown.
     Polls every 3 s while the tab is visible, every 15 s while it is hidden
     (so an ALARM still reaches a background tab), and at once when it is
     shown again. --}}
<script>
    window.azraLive = (() => {
        const url = @json(route('live'));
        const VISIBLE_MS = 3000;
        const HIDDEN_MS = 15000;
        const messageListeners = [];
        const stateListeners = [];
        let seq = null;
        let connected = false;
        let failures = 0;
        let busy = false;
        let timer = null;

        function setState(isConnected, resync) {
            const changed = isConnected !== connected;
            connected = isConnected;
            document.documentElement.dataset.liveFeed = connected ? 'up' : 'down';
            if (changed || resync) stateListeners.forEach((fn) => fn(connected, resync));
        }

        function schedule(ms) {
            clearTimeout(timer);
            timer = setTimeout(poll, ms ?? (document.hidden ? HIDDEN_MS : VISIBLE_MS));
        }

        async function poll() {
            if (busy) return;
            busy = true;
            try {
                const response = await fetch(seq === null ? url : `${url}?after=${seq}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: AbortSignal.timeout(10000),
                });
                // A redirect usually means the session expired.
                if (!response.ok || response.redirected) throw new Error(String(response.status));
                const data = await response.json();
                const wasDown = !connected && failures > 0;
                failures = 0;
                seq = data.seq;
                setState(true, data.resync || wasDown);
                for (const message of data.messages) {
                    for (const fn of messageListeners) {
                        try { fn(message); } catch (error) { console.error(error); }
                    }
                }
            } catch (error) {
                // One slow answer is not an outage; two in a row are.
                if (++failures >= 2) setState(false, false);
            } finally {
                busy = false;
                schedule();
            }
        }

        document.addEventListener('visibilitychange', () => { if (!document.hidden) schedule(0); });
        // Back/forward cache: a page restored from memory may be minutes old.
        window.addEventListener('pageshow', (event) => { if (event.persisted) schedule(0); });
        schedule(0);

        return {
            onMessage: (fn) => messageListeners.push(fn),
            onState: (fn) => stateListeners.push(fn),
            get connected() { return connected; },
        };
    })();
</script>
