{{-- Dashboard sensor wall: most urgent first, and the summary tiles as shortcuts.
     The server sorts the cards (DashboardController::STATUS_RANK: ALARM,
     SENSOR_FAULT, OFFLINE/unknown, NORMAL; within a group by device name, then
     sensor order = data-order). A live reading can change a card's status in the
     browser (resources/js/sensor-widgets.js sets data-status); only then does the
     card move. Becoming more urgent moves it at once; becoming less urgent waits
     SETTLE_MS, so a value hovering at an ALARM limit does not make cards jump
     every reading. data-sort-status = the status the card is sorted by.
     Tiles: data-wall-filter="ALARM" shows only those sensors (press again or
     "Tampilkan semua" to clear); data-jump="<id>" scrolls to that panel. The
     filter survives live refreshes (live-refresh:swapped), not a page reload. --}}
<script>
    (() => {
        const RANK = { ALARM: 0, SENSOR_FAULT: 1, OFFLINE: 2, NORMAL: 3 };
        const rank = (status) => RANK[status] ?? RANK.OFFLINE;
        const SETTLE_MS = 10000;
        const timers = new Map(); // card -> pending move down
        let filter = null;

        const wall = () => document.querySelector('[data-sensor-wall]');
        const sortStatus = (card) => card.dataset.sortStatus ?? card.dataset.status;

        function applyFilter() {
            document.querySelectorAll('#ops-summary [data-wall-filter]').forEach((tile) => {
                tile.setAttribute('aria-pressed', String(filter !== null && tile.dataset.wallFilter === filter));
            });
            const w = wall();
            if (!w) return;
            let shown = 0;
            for (const card of w.children) {
                const show = filter === null || card.dataset.status === filter;
                card.style.display = show ? '' : 'none';
                if (show) shown++;
            }
            const bar = document.querySelector('[data-wall-filter-bar]');
            if (bar) {
                bar.classList.toggle('hidden', filter === null);
                bar.classList.toggle('flex', filter !== null);
                bar.querySelector('[data-wall-filter-name]').textContent = filter ?? '';
                bar.querySelector('[data-wall-filter-empty]').classList.toggle('hidden', shown > 0);
            }
        }

        function resort() {
            const w = wall();
            if (!w) return;
            const cards = [...w.children];
            const sorted = [...cards].sort((a, b) => rank(sortStatus(a)) - rank(sortStatus(b)) || a.dataset.order - b.dataset.order);
            if (sorted.every((card, i) => card === cards[i])) return;
            // Slide cards to their new place instead of a jump (FLIP).
            const before = new Map(cards.map((card) => [card, card.getBoundingClientRect()]));
            sorted.forEach((card) => w.appendChild(card));
            for (const card of sorted) {
                const a = before.get(card);
                const b = card.getBoundingClientRect();
                const dx = a.left - b.left;
                const dy = a.top - b.top;
                if ((dx || dy) && card.style.display !== 'none') {
                    card.animate([{ transform: `translate(${dx}px, ${dy}px)` }, { transform: 'none' }], { duration: 300, easing: 'ease-out' });
                }
            }
        }

        // #ops-sensors is replaced on every live refresh; its parent is not.
        const root = document.getElementById('ops-sensors')?.parentElement;
        if (root) {
            new MutationObserver((records) => {
                let move = false;
                for (const record of records) {
                    const card = record.target;
                    if (card.parentElement?.dataset.sensorWall === undefined) continue;
                    const now = card.dataset.status;
                    if (now === record.oldValue) continue;
                    clearTimeout(timers.get(card));
                    timers.delete(card);
                    if (rank(now) <= rank(sortStatus(card))) {
                        card.dataset.sortStatus = now;
                        move = true;
                    } else {
                        timers.set(card, setTimeout(() => {
                            timers.delete(card);
                            if (!card.isConnected || card.dataset.status !== now) return;
                            card.dataset.sortStatus = now;
                            resort();
                            applyFilter();
                        }, SETTLE_MS));
                    }
                }
                if (move) resort();
                applyFilter();
            }).observe(root, { subtree: true, attributes: true, attributeFilter: ['data-status'], attributeOldValue: true });
        }

        document.addEventListener('live-refresh:swapped', () => {
            timers.forEach((timer) => clearTimeout(timer));
            timers.clear();
            applyFilter();
        });

        document.addEventListener('click', (event) => {
            const tile = event.target.closest('[data-wall-filter]');
            if (tile) {
                const value = tile.dataset.wallFilter || null;
                filter = value !== null && value !== filter ? value : null;
                applyFilter();
                if (filter !== null) document.getElementById('ops-sensors')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                return;
            }
            const jump = event.target.closest('[data-jump]');
            if (jump) document.getElementById(jump.dataset.jump)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    })();
</script>
