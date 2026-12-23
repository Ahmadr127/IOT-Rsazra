import './bootstrap';
import './sensor-widgets';
import './step-from-placeholder';

import Alpine from 'alpinejs';

window.Alpine = Alpine;

Alpine.start();

// "Pasang via USB" for admins: a large module (flashing tool), so only loaded there.
if (document.getElementById('usb-browser')) import('./usb-browser/panel');
