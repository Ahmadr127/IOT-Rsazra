// "Pasang via USB" without an agent: one card for every board plugged into the
// PC that has this page open. The browser reads and writes the board; the server
// says what the board is, hands out the firmware and settings, and registers it
// (UsbBrowserController, UsbInstalls). Markup: views/usb/_browser.blade.php.

import { diagnose } from './diagnose';
import { chipName, readBoard, sendSettings, sleep, USB_FILTERS, UserError, watchLog } from './serial';
import { writeFirmware } from './flash';

const root = document.getElementById('usb-browser');
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const part = (name, within = root) => within.querySelector(`[data-${name}]`);
const show = (element, visible) => { element.hidden = !visible; };

const cards = new Map(); // SerialPort -> Card
let leftover = null; // name and location typed on a card whose board was unplugged

const TASKS = { register: 'Pasang & daftarkan', reinstall: 'Pasang ulang', install: 'Pasang firmware', provision: 'Kirim setting' };
const KINDS = {
    unknown: 'Papan baru atau berisi firmware lain.',
    unconfigured: 'Firmware Azra, belum ada Wi-Fi dan alamat server.',
    lobby: 'Menunggu pendaftaran.',
    orphaned: 'Papan baru · belum terdaftar.',
    adopted: 'Sudah terdaftar:',
};

class ApiError extends UserError {
    constructor(message, status) {
        super(message);
        this.status = status;
    }
}

async function api(url, data = null) {
    const response = await fetch(url, {
        method: data ? 'POST' : 'GET',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
        body: data && JSON.stringify(data),
        cache: 'no-store',
    }).catch(() => null);
    if (!response) throw new ApiError('Server tidak bisa dihubungi. Cek jaringan PC ini, lalu coba lagi.', 0);
    const body = await response.json().catch(() => null);
    if (response.ok && body) return body;
    if ([401, 419].includes(response.status)) throw new ApiError('Sesi login habis. Muat ulang halaman ini, lalu masuk lagi.', response.status);
    throw new ApiError(Object.values(body?.errors ?? {})[0]?.[0] || body?.message || `Server menjawab ${response.status}.`, response.status);
}

let firmware = null; // { sha256, data }, kept for the next board
async function download({ sha256 }) {
    if (firmware?.sha256 !== sha256) {
        const response = await fetch(root.dataset.firmwareUrl, { cache: 'no-store' }).catch(() => null);
        if (!response?.ok) throw new UserError('Firmware tidak bisa diunduh dari server. Coba lagi.');
        const data = new Uint8Array(await response.arrayBuffer());
        const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', data));
        if ([...digest].map((byte) => byte.toString(16).padStart(2, '0')).join('') !== sha256) {
            throw new UserError('Firmware yang diunduh rusak (checksum tidak cocok). Coba lagi.');
        }
        firmware = { sha256, data };
    }
    return firmware.data;
}

class Card {
    constructor(port) {
        this.port = port;
        this.hello = null; // the board's own answer ("AZRA?") and when it gave it
        this.helloAt = 0;
        this.board = null; // what the server makes of it: { kind, device, known, register_url, install }
        this.mac = null; // read from the chip of a board that does not answer
        this.busy = false; // the port is in use
        this.task = null; // the running click: a TASKS key
        this.writing = false; // the flash holds half a program: do not leave now
        this.report = null; // URL that tells the server the running click failed
        this.following = false; // the server is registering the board
        this.registered = false; // registered from this page
        this.late = false; // the board does not show up at the server
        this.stopWatching = null; // set while the board's log is read
        this.install = null; // id of the running Pasang & daftarkan
        this.problem = null; // how far the board got ({ problem, message }), see diagnose.js
        this.gone = false; // unplugged
        this.error = '';
        this.log = [];

        this.element = part('card').content.firstElementChild.cloneNode(true);
        this.form = this.part('form');
        this.part('chip').textContent = chipName(port);
        this.form.addEventListener('submit', (event) => {
            event.preventDefault();
            this.run('register', this.typed());
        });
        this.part('check').addEventListener('click', () => this.check());
        this.part('install').addEventListener('click', () => this.run('install'));
        this.part('provision').addEventListener('click', () => this.run('provision'));
        this.part('reinstall').addEventListener('click', () => {
            // Not known: its entry went to another board, so this one starts over.
            const known = this.board?.known;
            const question = known
                ? `Pasang ulang papan "${this.board.device.name}"? Firmware ditulis ulang, lalu papan otomatis tersambung lagi ke perangkat yang sama. Nama, riwayat, batas alarm dan SIMS tetap.`
                : 'Perangkat ini sekarang memakai papan lain. Pasang ulang menghapus login papan ini; papan harus didaftarkan lagi. Lanjut?';
            if (confirm(question)) this.run(known ? 'reinstall' : 'install', { force: true, mac: this.mac });
        });
        part('boards').prepend(this.element);
    }

    part(name) {
        return part(name, this.element);
    }

    typed() {
        return { name: this.form.elements.name.value.trim(), location: this.form.elements.location.value.trim() };
    }

    // ---------- what the board is ----------

    check() {
        return this.use(async () => {
            this.board = null;
            this.mac = null;
            this.say('Memeriksa papan...');
            this.hello = await readBoard(this.port);
            this.helloAt = Date.now();
            await this.identify();
        });
    }

    known() {
        return { hello: this.hello, hello_age: Math.min(86400, Math.round((Date.now() - this.helloAt) / 1000)) };
    }

    async identify(mac = null) {
        this.board = await api(root.dataset.identifyUrl, { ...this.known(), mac });
        // This page was reloaded while the server was still busy with the board.
        if (this.board.install) this.follow(this.board.install);
    }

    // ---------- clicks ----------

    /** Runs `job` with the port to itself; shows how it ended. */
    async use(job) {
        if (this.busy || this.following || this.gone) return;
        this.busy = true;
        this.error = '';
        this.log = [];
        this.late = false;
        this.registered = false;
        this.install = null;
        this.problem = null;
        this.part('steps').replaceChildren();
        this.render();
        await this.unwatch();
        try {
            await job();
        } catch (error) {
            if (!(error instanceof UserError)) console.error(error);
            this.error = error.message;
        }
        // Unplugged while it was only being looked at: nothing to tell.
        if (this.gone && !this.task) this.remove();
        this.busy = false;
        this.task = null;
        this.writing = false;
        this.say('');
        this.render();
        this.awaitServer();
    }

    /**
     * register = firmware, settings, then registered by the server under the
     * typed name; reinstall = the same, back on the entry the board has;
     * install = firmware and settings; provision = settings only.
     */
    run(mode, fields = {}) {
        return this.use(async () => {
            this.task = mode;
            this.say('Menghubungi server...');
            this.render();
            const job = await api(root.dataset.startUrl, { mode, ...fields, ...this.known() });
            this.report = job.install?.failed;
            this.install = job.install?.id ?? null;
            try {
                const mac = job.firmware ? await this.flash(job.firmware, fields.force) : null;
                await this.settle(job.settings);
                this.writing = false;
                if (job.install) {
                    this.say('Papan selesai ditulis, lapor ke server...');
                    this.follow(job.install, await this.flashed(job.install.flashed, mac));
                } else {
                    await this.identify();
                }
            } catch (error) {
                if (this.report) await api(this.report, { message: error.message.slice(0, 500) }).catch(() => {});
                throw error;
            } finally {
                this.report = null;
            }
        });
    }

    async flash({ version, ...file }, force) {
        this.say('Mengunduh firmware dari server...');
        const image = await download(file);
        const texts = {
            connect: 'Menghubungi papan...',
            erase: 'Menghapus isi lama papan (bisa sampai 1 menit)...',
            write: `Menulis firmware ${version}...`,
            retry: 'Sambungan USB terganggu, menyambung lagi...',
            verify: 'Memeriksa hasil tulisan...',
        };
        const stuck = setTimeout(() => this.say('Menghubungi papan... Belum masuk juga? Tahan tombol BOOT di papan sampai persentase muncul.'), 5000);
        try {
            return await writeFirmware(this.port, image, {
                erase: document.getElementById('usb-erase').checked,
                log: (text) => this.log.push(text.trim()),
                onStep: (step, percent) => {
                    if (step !== 'connect') clearTimeout(stuck);
                    this.say(texts[step], step === 'write' ? percent : null);
                },
                approve: async (mac) => {
                    clearTimeout(stuck);
                    // A board that did not say who it is may still be a registered one.
                    if (!this.hello && !force) {
                        this.mac = mac;
                        await this.identify(mac);
                        if (this.board.device) throw new UserError(`Papan ini sudah terdaftar sebagai ${this.board.device.name}, jadi belum ditulis apa pun. Klik Pasang ulang untuk memasangnya lagi di perangkat itu.`);
                    }
                    // From here on the old program and its login are gone.
                    this.hello = null;
                    // Kept, so a reinstall that fails halfway can be repeated.
                    this.mac = mac;
                    this.board = this.task === 'reinstall' ? { ...this.board, kind: 'unknown' } : { kind: 'unknown' };
                    this.writing = true;
                },
            });
        } finally {
            clearTimeout(stuck);
        }
    }

    /** Wi-Fi, server and lobby password; the board restarts with them and tells who it is now. */
    async settle(settings) {
        this.say('Mengirim Wi-Fi dan alamat server ke papan...');
        // Without the reset wire the board is still in flash mode here, until someone restarts it.
        const stuck = setTimeout(() => this.say('Mengirim Wi-Fi dan alamat server... Papan belum menjawab: tekan tombol EN/RST di papan.'), 8000);
        try {
            const { hello, line } = await sendSettings(this.port, settings);
            this.hello = hello;
            this.helloAt = Date.now();
            this.watch(line);
        } finally {
            clearTimeout(stuck);
        }
    }

    /** The board is ready; the server must hear it, also when the network blinks. */
    async flashed(url, mac) {
        for (let tries = 5; ; tries--) {
            try {
                return await api(url, { mac, ...this.known() });
            } catch (error) {
                if (error.status || tries <= 1) throw error;
                await sleep(2000);
            }
        }
    }

    // ---------- the board's log ----------

    /** Reads how the board gets on with Wi-Fi and server, and tells the server each change. */
    watch(line = null) {
        if (this.stopWatching || this.gone) return;
        let last = '';
        let reports = Promise.resolve();
        const stop = watchLog(this.port, (text) => {
            const found = diagnose(text);
            const key = JSON.stringify(found);
            if (!found || key === last) return;
            last = key;
            reports = reports.then(async () => {
                if (this.stopWatching !== stop) return;
                const { message } = await api(root.dataset.diagnosisUrl, { ...found, ssid: this.hello?.wifi_ssid || null, install: this.install });
                if (this.stopWatching !== stop) return;
                this.problem = { ...found, message };
                this.render();
            }).catch(() => {
                last = ''; // not delivered: the board says it again in a few seconds
            });
        }, line);
        this.stopWatching = stop;
    }

    async unwatch() {
        const stop = this.stopWatching;
        this.stopWatching = null;
        await stop?.();
    }

    // ---------- waiting for the server ----------

    /** Shows the server's steps until the board is registered or that failed. */
    async follow({ id, show: url }, state = null) {
        this.following = true;
        this.install = id;
        this.render();
        for (;;) {
            if (state) this.part('steps').innerHTML = state.html; // rendered by usb/_install_steps
            if (state && !state.open) break;
            if (state?.status === 'waiting' && !this.busy) this.watch();
            await sleep(2000);
            try {
                state = await api(url);
            } catch (error) {
                state = null; // server or network briefly away: ask again
                if (![401, 403, 404, 419].includes(error.status)) continue;
                this.error = error.message;
                break;
            }
        }
        await this.unwatch();
        this.following = false;
        this.registered = state?.status === 'registered';
        if (this.registered) this.form.reset();
        if (state) await this.identify().catch(() => {});
        this.render();
    }

    /** Has its Wi-Fi and server, but the server has not heard of it yet. */
    get expected() {
        return this.board?.kind === 'lobby' && !this.board.register_url;
    }

    /** Such a board shows up within a minute; then it can be registered ("Daftarkan"). */
    async awaitServer() {
        const turn = (this.turn = {}); // a later click starts its own
        for (let seconds = 3; seconds <= 120 && this.expected; seconds += 3) {
            await sleep(3000);
            if (this.turn !== turn || this.busy || this.following || this.gone) return;
            this.watch();
            await this.identify().catch(() => {});
            this.late = seconds >= 60 && this.expected;
            this.render();
        }
        if (this.turn === turn && !this.busy && !this.following) await this.unwatch();
    }

    // ---------- the card ----------

    say(text, percent = null) {
        this.part('progress-text').textContent = percent === null ? text : `${text} ${Math.floor(percent)}%`;
        this.part('bar').style.width = `${percent ?? 0}%`;
        show(this.part('track'), percent !== null);
    }

    render() {
        const { board, busy, hello } = this;
        const kind = board?.kind;
        const free = !busy && !this.following && !this.gone;
        const azra = free && hello !== null;

        this.part('identity').textContent = hello
            ? `MAC ${hello.mac} · fw ${hello.fw}${kind === 'lobby' ? ` · kode ${String(hello.code).toUpperCase()}` : ''}`
            : '';
        show(this.part('kind'), !busy && !this.following && kind);
        this.part('kind-text').textContent = this.expected ? 'Firmware Azra, menunggu papan muncul di server...' : KINDS[kind] ?? '';
        if (board?.device && kind !== 'adopted') this.part('kind-text').textContent += ' Papan ini sudah punya perangkat:';
        const device = this.part('device');
        show(device, board?.device);
        device.textContent = board?.device?.name ?? '';
        if (board?.device) device.href = board.device.url;

        show(this.part('progress'), busy);
        show(this.part('task'), this.task);
        this.part('task').textContent = this.task === 'register' ? `${TASKS.register}: ${this.typed().name}` : TASKS[this.task] ?? '';
        show(this.part('stay'), this.task);
        show(this.part('done'), this.registered);
        // Known from its log at once; without a log only that it takes too long.
        const stuck = !this.install && this.expected && this.problem && (this.late || ['wifi', 'server', 'login'].includes(this.problem.problem));
        show(this.part('problem'), free && stuck);
        this.part('problem').textContent = stuck ? this.problem.message : '';
        show(this.part('late'), free && this.late && !stuck);
        this.part('ssid').textContent = hello?.wifi_ssid || '(kosong)';
        show(this.part('error'), this.error);
        this.part('error').textContent = this.error;
        show(this.part('log'), this.error && this.log.length);
        this.part('log-text').textContent = this.log.join('\n');

        // While the board is checked the form can already be filled in.
        show(this.form, !this.task && !this.following && !this.gone && !this.registered && kind !== 'adopted' && !board?.device);
        this.part('submit').disabled = !free || !kind;
        show(this.part('actions'), free);
        const register = this.part('register');
        show(register, board?.register_url);
        if (board?.register_url) register.href = board.register_url;
        register.textContent = board?.device ? 'Sambungkan kembali' : 'Daftarkan';
        show(this.part('install'), kind && kind !== 'adopted' && !board.device);
        show(this.part('provision'), azra);
        show(this.part('reinstall'), kind === 'adopted' || board?.device);
        show(part('empty'), !cards.size);
    }

    unplugged() {
        this.gone = true;
        // The card stays while it has something to tell: the server is still
        // registering the board, or did, or a running click is about to fail.
        if (!this.registered && !this.following) {
            leftover = this.typed();
            if (!this.busy) this.remove();
        }
        this.render();
    }

    remove() {
        cards.delete(this.port);
        this.element.remove();
    }
}

function add(port) {
    let card = cards.get(port);
    if (!card) {
        // A board that comes back replaces the card on which it was lost.
        cards.forEach((old) => {
            if (old.gone && !old.busy && !old.following && !old.registered) old.remove();
        });
        card = new Card(port);
        cards.set(port, card);
        if (leftover) {
            card.form.elements.name.value = leftover.name;
            card.form.elements.location.value = leftover.location;
            leftover = null;
        }
    }
    card.check();
}

function copyButtons() {
    root.querySelectorAll('[data-copy]').forEach((button) => button.addEventListener('click', () => {
        // navigator.clipboard is off on a plain http address, which is when this is needed.
        const field = Object.assign(document.createElement('textarea'), { value: button.previousElementSibling.textContent });
        button.after(field);
        field.select();
        document.execCommand('copy');
        field.remove();
        button.textContent = 'Tersalin';
    }));
}

function start() {
    show(part('loading'), false);
    const browser = navigator.userAgent;
    if (!/Chrome\//.test(browser) || /Android|Mobile/.test(browser)) {
        show(part('unsupported'), true);
        return;
    }
    if (!window.isSecureContext) {
        part('flag').textContent = `${/Edg\//.test(browser) ? 'edge' : 'chrome'}://flags/#unsafely-treat-insecure-origin-as-secure`;
        part('origin').textContent = location.origin;
        show(part('insecure'), true);
        copyButtons();
        return;
    }
    if (!navigator.serial) {
        show(part('unsupported'), true);
        return;
    }

    show(part('connect'), true);
    show(part('empty'), true);
    part('connect').addEventListener('click', async () => {
        try {
            add(await navigator.serial.requestPort({ filters: USB_FILTERS }));
        } catch (error) {
            if (error.name !== 'NotFoundError') throw error; // NotFoundError: closed without choosing
        }
    });
    // Boards allowed earlier appear by themselves, now and when plugged in later.
    navigator.serial.addEventListener('connect', (event) => add(event.target));
    navigator.serial.addEventListener('disconnect', (event) => cards.get(event.target)?.unplugged());
    navigator.serial.getPorts().then((ports) => ports.filter((port) => port.connected !== false).forEach(add));

    window.addEventListener('beforeunload', (event) => {
        if ([...cards.values()].some((card) => card.writing)) event.preventDefault();
    });
    // Left anyway: tell the server, or the name stays reserved until the click times out.
    window.addEventListener('pagehide', () => cards.forEach((card) => {
        if (!card.report) return;
        const form = new FormData();
        form.append('_token', csrf);
        form.append('message', 'Halaman Pasang via USB ditutup saat memasang.');
        navigator.sendBeacon(card.report, form);
    }));
}

start();
