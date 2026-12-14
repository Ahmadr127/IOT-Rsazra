{{-- Perangkat page search + filters (#device-filter) over the rows of #device-list.
     Filtering runs in the browser on every keystroke, again after each live
     refresh swap, and the choice is written to the URL (replaceState) so a
     reload or a shared link shows the same view. Classic script, not a module:
     it runs before first paint, so filtered rows never flash. --}}
<script>
    (() => {
        const form = document.getElementById('device-filter');
        if (!form) return;
        const q = form.elements.q;
        const lokasi = form.elements.lokasi;
        const status = form.elements.status;
        const reset = form.querySelector('[data-filter-reset]');

        function apply() {
            const words = q.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
            const rows = document.querySelectorAll('#device-list [data-device-row]');
            let shown = 0;
            for (const row of rows) {
                const match = words.every((w) => row.dataset.search.includes(w))
                    && (!lokasi.value || row.dataset.location === lokasi.value)
                    && (!status.value || row.dataset.status === status.value);
                row.hidden = !match;
                if (match) shown++;
            }
            const filtering = words.length > 0 || lokasi.value !== '' || status.value !== '';
            const empty = document.querySelector('#device-list [data-filter-empty]');
            if (empty) empty.hidden = shown > 0;
            const count = document.querySelector('#device-list [data-filter-count]');
            if (count) count.textContent = filtering ? ` · ${shown} ditampilkan` : '';
            reset.hidden = !filtering;
        }

        function saveToUrl() {
            const url = new URL(window.location.href);
            for (const [key, el] of [['q', q], ['lokasi', lokasi], ['status', status]]) {
                const value = el.value.trim();
                if (value) url.searchParams.set(key, value); else url.searchParams.delete(key);
            }
            window.history.replaceState(window.history.state, '', url);
        }

        form.addEventListener('input', () => { apply(); saveToUrl(); });
        q.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && q.value) { q.value = ''; apply(); saveToUrl(); }
        });
        reset.addEventListener('click', () => {
            q.value = ''; lokasi.value = ''; status.value = '';
            apply(); saveToUrl(); q.focus();
        });
        document.addEventListener('live-refresh:swapped', apply);
        apply();
    })();
</script>
