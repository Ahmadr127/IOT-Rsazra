// Live updates of the sensor widgets (x-sensor.widget) on the Dashboard and
// the device page. The server draws each widget; a live reading
// ("live-refresh:reading", see partials/live-refresh) moves the gauge needle,
// switches the lamp, adds a point to the small chart (every reading) and recolours the card by the
// sensor's own status. The number text itself is filled by live-refresh (data-live).
// The same status rule as DeviceChannel::status().

const COLORS = { NORMAL: '#047857', ALARM: '#DC2626', SENSOR_FAULT: '#D97706', OFFLINE: '#A1A1AA' };
const DAY = 86400000;
const MIN_SPAN = 600000; // the small chart shows at least 10 minutes
// Every live reading (about every 2 s) is drawn as its own point. Points older
// than RAW_MS are folded into buckets like the server's history (SensorWidget::spark:
// span / 144, between 1 and 10 minutes), so an open page stays light all day.
const RAW_MS = 600000;
const BUCKET_MIN = 60000;
const BUCKET_MAX = 600000;
const BUCKET_POINTS = 144;
const COMPACT_EVERY = 60000;
const MAX_POINTS = 3000; // safety cap, never reached in normal use
const lastCompact = new WeakMap(); // chart -> time of its last fold
const mono = { family: '"IBM Plex Mono", ui-monospace, monospace', size: 10 };
const charts = new Map(); // canvas -> Chart

const num = (s) => (s === undefined || s === '' ? null : Number(s));

function statusOf(el, v) {
    if (el.dataset.online !== '1') return 'OFFLINE';
    if (v === null || v === undefined) return 'SENSOR_FAULT';
    if (el.dataset.digital === '1') {
        const on = v >= 0.5;
        const when = el.dataset.alarmWhen;
        return (when === 'on' && on) || (when === 'off' && !on) ? 'ALARM' : 'NORMAL';
    }
    const lo = num(el.dataset.ruleMin);
    const hi = num(el.dataset.ruleMax);
    return (lo !== null && v < lo) || (hi !== null && v > hi) ? 'ALARM' : 'NORMAL';
}

// x axis of the small chart: from its first point (at most 24 hours back,
// at least 10 minutes) to now, so a board with minutes of history still
// shows a line instead of a sliver at the right edge.
function setRange(chart, now) {
    const data = chart.data.datasets[0].data;
    const first = data.length ? data[0].x : now;
    chart.options.scales.x.min = Math.max(now - DAY, Math.min(first, now - MIN_SPAN));
    chart.options.scales.x.max = now;
}

// Faint dashed lines at the ALARM limits of the small chart (data-limit-lo/-hi).
const limitLines = {
    id: 'sparkLimits',
    afterDatasetsDraw(chart) {
        const { ctx, chartArea: a, scales: { y } } = chart;
        const limits = chart.options.plugins.sparkLimits?.values ?? [];
        ctx.save();
        ctx.strokeStyle = '#DC262666';
        ctx.lineWidth = 1;
        ctx.setLineDash([4, 3]);
        limits.forEach((v) => {
            const py = y.getPixelForValue(v);
            if (py < a.top || py > a.bottom) return;
            ctx.beginPath();
            ctx.moveTo(a.left, py);
            ctx.lineTo(a.right, py);
            ctx.stroke();
        });
        ctx.restore();
    },
};

// One Y scale per group of charts (data-scale: sensor type + base range), so
// cards of the same type always share it. Exact min/max: the ALARM limits'
// gauge range, widened for every card of the group together when a reading
// anywhere in it goes beyond (a spike stays visible). Labels sit on the
// limits only (or the ends when there are none), never rounded "nice" ticks.
// A card with a fixed scale ("Atur tampilan kartu", data-fixed) is its own
// group and keeps exactly its min/max: readings beyond it are cut off.
function syncScales() {
    const groups = new Map();
    charts.forEach((chart, canvas) => {
        const key = canvas.dataset.scale || '';
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push([chart, canvas]);
    });
    groups.forEach((members) => {
        const canvas = members[0][1];
        const baseLo = num(canvas.dataset.yMin);
        const baseHi = num(canvas.dataset.yMax);
        let lo = Infinity;
        let hi = -Infinity;
        members.forEach(([chart]) => chart.data.datasets[0].data.forEach(({ y }) => {
            if (Number.isFinite(y)) { lo = Math.min(lo, y); hi = Math.max(hi, y); }
        }));
        let min = baseLo;
        let max = baseHi;
        if (canvas.dataset.fixed === '1' && min !== null && max !== null) {
            // exact, never widened
        } else if (min === null || max === null) {
            if (lo > hi) return; // no limits and no data yet: leave it automatic
            const pad = Math.max((hi - lo) * 0.1, Math.abs(hi) * 0.01, 0.5);
            min = lo - pad;
            max = hi + pad;
        } else if (lo < min || hi > max) {
            const pad = (Math.max(max, hi) - Math.min(min, lo)) * 0.05;
            if (lo < min) min = lo - pad;
            if (hi > max) max = hi + pad;
        }
        members.forEach(([chart]) => {
            const y = chart.options.scales.y;
            if (y.min === min && y.max === max) return;
            y.min = min;
            y.max = max;
            chart.update('none');
        });
    });
}

const tickLabel = (v) => String(Number(Number(v).toFixed(2)));

function paintChart(chart, color) {
    const ds = chart.data.datasets[0];
    ds.borderColor = color;
    ds.backgroundColor = color + '1f';
    ds.pointBackgroundColor = color;
}

function paintLamp(lamp, on, color) {
    lamp.style.backgroundColor = on ? color : '#f4f4f5';
    lamp.style.borderColor = on ? color : '#d4d4d8';
    lamp.style.boxShadow = on ? `0 0 0 4px ${color}33` : 'none';
}

function update(el, v, at) {
    const status = statusOf(el, v);
    const color = COLORS[status];
    // Card border and background tint (app.css, .sensor-widget[data-status]).
    el.dataset.status = status;
    const badge = el.querySelector('[data-widget-status]');
    if (badge) {
        badge.className = 'status status-' + status.toLowerCase();
        badge.textContent = status;
    }
    el.querySelectorAll('[data-widget-value]').forEach((n) => { n.style.color = color; });

    const needle = el.querySelector('[data-needle]');
    if (needle) {
        const svg = needle.closest('svg');
        const lo = num(svg.dataset.rangeMin);
        const hi = num(svg.dataset.rangeMax);
        needle.style.display = v === null ? 'none' : '';
        if (v !== null && hi > lo) {
            const f = Math.max(0, Math.min(1, (v - lo) / (hi - lo)));
            needle.setAttribute('transform', `rotate(${(f * 180).toFixed(2)} 100 100)`);
        }
    }

    const lamp = el.querySelector('[data-lamp]');
    if (lamp) paintLamp(lamp, v !== null && v >= 0.5, color);

    const canvas = el.querySelector('canvas[data-spark]');
    const chart = canvas && charts.get(canvas);
    if (chart) paintChart(chart, color);
    if (chart && v !== null && Number.isFinite(at)) {
        const data = chart.data.datasets[0].data;
        const last = data[data.length - 1];
        if (last && at <= last.x) last.y = v; // same or out-of-order message
        else data.push({ x: at, y: v });
        while (data.length && data[0].x < at - DAY) data.shift();
        if (at - (lastCompact.get(chart) ?? 0) >= COMPACT_EVERY) {
            compact(data, at);
            lastCompact.set(chart, at);
        }
        if (data.length > MAX_POINTS) data.splice(0, data.length - MAX_POINTS);
        setRange(chart, at);
        const empty = el.querySelector('[data-spark-empty]');
        if (empty) empty.style.display = 'none';
        syncScales();
    }
    if (chart) chart.update('none');
}

// Folds points older than RAW_MS into buckets of span/144 (1 to 10 minutes),
// the same rule as the server's history: each bucket becomes one point, the
// average of its readings, at the time of its newest one. A bucket the server
// already made stays as it is (one point per bucket).
function compact(data, now) {
    if (data.length < 2) return;
    const size = Math.max(BUCKET_MIN, Math.min(BUCKET_MAX, Math.floor((now - data[0].x) / BUCKET_POINTS)));
    const cut = now - RAW_MS;
    const out = [];
    let i = 0;
    while (i < data.length && data[i].x < cut) {
        const key = Math.floor(data[i].x / size);
        let sum = 0;
        let n = 0;
        let x = data[i].x;
        while (i < data.length && data[i].x < cut && Math.floor(data[i].x / size) === key) {
            const w = data[i].n ?? 1;
            sum += data[i].y * w;
            n += w;
            x = data[i].x;
            i++;
        }
        out.push({ x, y: Math.round((sum / n) * 1000) / 1000, n });
    }
    if (out.length === i) return; // nothing to fold
    data.splice(0, i, ...out);
}

function initCharts() {
    if (!window.Chart) return;
    document.querySelectorAll('canvas[data-spark]').forEach((canvas) => {
        if (charts.has(canvas)) return;
        const points = JSON.parse(canvas.dataset.spark || '[]').map(([x, y]) => ({ x, y }));
        const now = Number(canvas.dataset.now) || Date.now();
        const color = canvas.dataset.color || COLORS.NORMAL;
        const limits = [num(canvas.dataset.limitLo), num(canvas.dataset.limitHi)].filter((v) => v !== null);
        const time = (ms) => (window.formatViewerTime ? window.formatViewerTime(ms, 'time') : new Date(ms).toLocaleTimeString());
        const chart = new window.Chart(canvas, {
            type: 'line',
            // A lone point is drawn as a dot (no line through one point yet).
            data: { datasets: [{ data: points, borderColor: color, backgroundColor: color + '1f', fill: true, borderWidth: 1.5,
                pointRadius: (ctx) => (ctx.dataset.data.length < 2 ? 3 : 0), pointBackgroundColor: color, clip: 4, tension: 0.2, spanGaps: true }] },
            plugins: [limitLines],
            options: {
                layout: { padding: { top: 4, right: 4 } },
                animation: false,
                maintainAspectRatio: false,
                parsing: false,
                interaction: { intersect: false, mode: 'nearest', axis: 'x' },
                plugins: { sparkLimits: { values: limits }, legend: { display: false }, tooltip: { callbacks: { title: (items) => (items.length ? time(items[0].parsed.x) : '') } } },
                scales: {
                    x: { type: 'linear', display: false },
                    // min/max are set by syncScales(), the same for one sensor type.
                    y: {
                        afterBuildTicks: (axis) => {
                            if (!Number.isFinite(axis.min) || !Number.isFinite(axis.max)) return;
                            const inside = limits.filter((v) => v >= axis.min && v <= axis.max);
                            axis.ticks = (inside.length ? inside : [axis.min, axis.max]).map((value) => ({ value }));
                        },
                        ticks: { color: '#71717a', font: mono, callback: tickLabel },
                        grid: { color: '#f4f4f5' },
                        border: { display: false },
                    },
                },
            },
        });
        setRange(chart, now);
        chart.update('none');
        charts.set(canvas, chart);
    });
    syncScales();
}

function destroyCharts() {
    charts.forEach((chart) => chart.destroy());
    charts.clear();
}

document.addEventListener('live-refresh:reading', ({ detail }) => {
    const at = Date.parse(detail.live?.at);
    document.querySelectorAll(`.sensor-widget[data-device="${CSS.escape(detail.identifier)}"]`).forEach((el) => {
        const field = 'ch_' + el.dataset.key;
        if (!(field in detail.live)) return;
        const v = detail.live[field];
        update(el, v === null || v === undefined ? null : Number(v), at);
    });
});
document.addEventListener('live-refresh:before-swap', destroyCharts);
document.addEventListener('live-refresh:swapped', initCharts);

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initCharts);
else initCharts();
