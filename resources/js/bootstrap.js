import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Live updates use pusher-js from a CDN in resources/views/partials/live-refresh.blade.php.
