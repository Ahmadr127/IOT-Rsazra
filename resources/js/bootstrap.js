// Chart.js and pusher-js are bundled here instead of loaded from a CDN, so
// pages keep working (and are not held up) when the laptop has slow or no
// internet. Inline page scripts that use them are type="module", so they run
// after this bundle.
import Chart from 'chart.js/auto';
import Pusher from 'pusher-js';

window.Chart = Chart;
window.Pusher = Pusher;
