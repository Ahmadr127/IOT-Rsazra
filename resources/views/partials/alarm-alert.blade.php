{{-- Keeps the ALARM banner (partials/alarm-banner) live on every page, puts the
     ALARM count in the tab title and beeps while an ALARM is not acknowledged.
     Live: re-fetches the banner on any device state/connection change from
     the live feed (layouts/partials/live-feed), at most every 5 s while an
     alarming device sends readings (its values), and every 60 s anyway (a
     device timing out to OFFLINE sends nothing). While the feed is
     unreachable it polls every 15 s.
     Sound: browsers keep audio off until the first click or key press on the
     page; until then a hint shows. "Matikan bunyi" is remembered in this
     browser (localStorage) for all tabs. With several tabs open only one beeps. --}}
{{-- type="module": runs after the app bundle. --}}
<script type="module">
    (() => {
        let banner = document.getElementById('alarm-banner');
        if (!banner) return;
        const url = @json(route('alarms.banner'));
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        const KEY_MUTED = 'azra-alarm-muted';
        const KEY_LAST_BEEP = 'azra-alarm-last-beep';
        const baseTitle = document.title;
        let muted = localStorage.getItem(KEY_MUTED) === '1';
        let audio = null;

        const count = () => Number(banner.dataset.count) || 0;
        const eventIds = () => (banner.dataset.events || '').split(',').filter(Boolean);

        function ensureAudio() {
            if (!audio) {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) return null;
                audio = new Ctx();
            }
            return audio;
        }

        function render() {
            const n = count();
            document.title = n > 0 ? `(${n}) ALARM · ${baseTitle}` : baseTitle;
            const button = banner.querySelector('[data-alarm-mute]');
            if (button) {
                button.textContent = muted ? 'Nyalakan bunyi' : 'Matikan bunyi';
                button.setAttribute('aria-pressed', muted ? 'true' : 'false');
            }
            const hint = banner.querySelector('[data-alarm-sound-hint]');
            if (hint) hint.classList.toggle('hidden', muted || n === 0 || audio?.state === 'running');
        }

        // The first click or key press anywhere lets the page play sound.
        const unlock = () => {
            const ctx = ensureAudio();
            if (ctx && ctx.state !== 'running') ctx.resume().then(render).catch(() => {});
        };
        for (const type of ['pointerdown', 'keydown', 'touchstart']) {
            document.addEventListener(type, unlock, { capture: true, passive: true });
        }

        function tone(ctx, at, freq) {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'square';
            osc.frequency.value = freq;
            gain.gain.setValueAtTime(0.0001, at);
            gain.gain.exponentialRampToValueAtTime(0.15, at + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.18);
            osc.connect(gain).connect(ctx.destination);
            osc.start(at);
            osc.stop(at + 0.2);
        }

        function beep() {
            if (muted || count() === 0) return;
            const ctx = ensureAudio();
            if (!ctx || ctx.state !== 'running') { render(); return; }
            // Several tabs open: whichever comes first beeps for this round.
            const last = Number(localStorage.getItem(KEY_LAST_BEEP)) || 0;
            if (Date.now() - last < 1500) return;
            localStorage.setItem(KEY_LAST_BEEP, String(Date.now()));
            const t = ctx.currentTime;
            tone(ctx, t, 880);
            tone(ctx, t + 0.25, 880);
        }
        setInterval(beep, 2000);

        let busy = false;
        let again = false;
        async function refresh() {
            if (busy) { again = true; return; }
            busy = true;
            try {
                const response = await fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: AbortSignal.timeout(10000),
                });
                // A redirect usually means the session expired; keep what is shown.
                if (!response.ok || response.redirected) return;
                const { html } = await response.json();
                const template = document.createElement('template');
                template.innerHTML = html.trim();
                const next = template.content.firstElementChild;
                if (!next || next.id !== 'alarm-banner') return;
                const before = new Set(eventIds());
                banner.replaceWith(next);
                banner = next;
                if (count() > 0) ensureAudio();
                render();
                if (eventIds().some((id) => !before.has(id))) beep();
            } catch (error) {
                // Server briefly unreachable; the next message or poll retries.
            } finally {
                busy = false;
                if (again) { again = false; refresh(); }
            }
        }

        document.addEventListener('click', (event) => {
            if (!event.target.closest('[data-alarm-mute]')) return;
            muted = !muted;
            localStorage.setItem(KEY_MUTED, muted ? '1' : '0');
            render();
        });
        window.addEventListener('storage', (event) => {
            if (event.key === KEY_MUTED) { muted = event.newValue === '1'; render(); }
        });

        // Acknowledge button: send without leaving the page; a plain form post if that fails.
        document.addEventListener('submit', async (event) => {
            const form = event.target.closest('form[data-alarm-ack]');
            if (!form) return;
            event.preventDefault();
            const button = form.querySelector('button');
            if (button) button.disabled = true;
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    body: new FormData(form),
                });
                if (!response.ok) throw new Error(String(response.status));
            } catch (error) {
                form.submit();
                return;
            }
            refresh();
        });

        let connected = false;
        let everConnected = false;
        let lastReadingRefresh = 0;
        let readingTimer = null;
        const live = window.azraLive;
        if (live) {
            connected = live.connected;
            everConnected = connected;
            live.onMessage((message) => {
                if (message.kind === 'lobby') return;
                if (message.kind === 'reading') {
                    // Only alarming devices' values are in the banner.
                    if (!JSON.parse(banner.dataset.devices || '[]').includes(message.identifier) || readingTimer) return;
                    const wait = Math.max(0, 5000 - (Date.now() - lastReadingRefresh));
                    readingTimer = setTimeout(() => { readingTimer = null; lastReadingRefresh = Date.now(); refresh(); }, wait);
                    return;
                }
                refresh();
            });
            live.onState((isConnected, resync) => {
                const wasConnected = connected;
                connected = isConnected;
                // The banner came with the page: only catch up after an outage or a gap.
                if (connected && (!wasConnected || resync) && (everConnected || resync)) refresh();
                if (connected) everConnected = true;
            });
        }
        let ticks = 0;
        setInterval(() => {
            ticks++;
            if (!connected || ticks % 4 === 0) refresh();
        }, 15000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
        window.addEventListener('pageshow', (event) => { if (event.persisted) refresh(); });

        if (count() > 0) ensureAudio();
        render();
    })();
</script>
