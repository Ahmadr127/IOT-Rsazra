<script>
    // Times are shown in this browser's timezone. The server reads it from the
    // "tz" cookie (UseViewerTimezone); on the first visit, or after the
    // timezone changes, reload once so the page is drawn in the right one.
    (() => {
        const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
        if (!tz) return;
        const read = () => (document.cookie.match(/(?:^|;\s*)tz=([^;]*)/) || [])[1];
        if (read() === encodeURIComponent(tz)) return;
        document.cookie = 'tz=' + encodeURIComponent(tz) + '; path=/; max-age=31536000; SameSite=Lax';
        if (read() === encodeURIComponent(tz) && document.documentElement.dataset.tz !== tz) location.reload();
    })();

    // Formats an ISO time as d/m/Y H:i:s ('datetime') or H:i:s ('time') here.
    window.formatViewerTime = (iso, style = 'datetime') => {
        const d = new Date(iso);
        if (isNaN(d)) return '—';
        const p = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(d).map(x => [x.type, x.value]));
        const time = `${p.hour}:${p.minute}:${p.second}`;
        return style === 'time' ? time : `${p.day}/${p.month}/${p.year} ${time}`;
    };
</script>
