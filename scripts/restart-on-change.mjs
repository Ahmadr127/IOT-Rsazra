// Menjalankan satu perintah dan me-restart-nya kalau kode berubah.
// Dipakai oleh scripts/dev.mjs untuk `php artisan mqtt:listen`, yang berjalan
// terus dan tidak membaca ulang kode PHP sendiri.
//
//   node scripts/restart-on-change.mjs php artisan mqtt:listen
//
// - Restart otomatis kalau ada file berubah di app/, config/, routes/,
//   bootstrap/, database/ atau .env.
// - Ketik `rs` lalu Enter untuk restart manual.
// - Kalau perintah berhenti sendiri (error), dijalankan lagi setelah 3 detik.

import { spawn } from 'node:child_process';
import { statSync, watch } from 'node:fs';
import { createInterface } from 'node:readline';
import { join } from 'node:path';

const [command, ...args] = process.argv.slice(2);
if (!command) {
    console.error('Pemakaian: node scripts/restart-on-change.mjs <perintah> [argumen...]');
    process.exit(1);
}

const root = process.cwd();
const watchDirs = ['app', 'config', 'routes', 'bootstrap', 'database'];
const watchFiles = ['.env'];
const DEBOUNCE_MS = 1000;
const CRASH_RESTART_MS = 3000;

let child = null;
let stopping = false;
let restartTimer = null;
let startedAt = 0;

function start() {
    startedAt = Date.now();
    child = spawn(command, args, { stdio: ['ignore', 'inherit', 'inherit'] });
    const current = child;

    current.on('error', (error) => {
        console.error(`[restart] Gagal menjalankan ${command}: ${error.message}`);
    });

    current.on('exit', (code, signal) => {
        if (current !== child) {
            return; // proses lama yang sengaja dihentikan untuk restart
        }
        child = null;
        if (stopping) {
            process.exit(0);
        }
        console.log(`[restart] Berhenti (kode ${code ?? signal}). Dijalankan lagi dalam ${CRASH_RESTART_MS / 1000} detik...`);
        setTimeout(() => {
            if (!stopping && !child) {
                start();
            }
        }, CRASH_RESTART_MS);
    });
}

function restart(reason) {
    console.log(`[restart] ${reason} -> restart ${[command, ...args].join(' ')}`);
    const old = child;
    child = null;
    if (old && old.exitCode === null) {
        old.once('exit', () => start());
        old.kill();
    } else {
        start();
    }
}

function scheduleRestart(reason) {
    clearTimeout(restartTimer);
    restartTimer = setTimeout(() => restart(reason), DEBOUNCE_MS);
}

function isRelevant(file) {
    return file && /\.(php|json)$/i.test(file);
}

// Windows juga mengirim event saat file hanya dibaca, jadi cek waktu ubahnya.
function changedSinceStart(path) {
    try {
        return statSync(path).mtimeMs > startedAt;
    } catch {
        return true; // file dihapus
    }
}

for (const dir of watchDirs) {
    try {
        watch(join(root, dir), { recursive: true }, (_event, file) => {
            if (isRelevant(file) && !String(file).startsWith('cache') && changedSinceStart(join(root, dir, String(file)))) {
                scheduleRestart(`${dir}/${String(file).replaceAll('\\', '/')} berubah`);
            }
        });
    } catch {
        // folder tidak ada: lewati
    }
}

for (const file of watchFiles) {
    try {
        watch(join(root, file), () => {
            if (changedSinceStart(join(root, file))) {
                scheduleRestart(`${file} berubah`);
            }
        });
    } catch {
        // file tidak ada: lewati
    }
}

createInterface({ input: process.stdin }).on('line', (line) => {
    if (line.trim().toLowerCase() === 'rs') {
        restart('Restart manual');
    }
});

function shutdown() {
    stopping = true;
    clearTimeout(restartTimer);
    if (child && child.exitCode === null) {
        child.kill();
        setTimeout(() => process.exit(0), 3000).unref();
    } else {
        process.exit(0);
    }
}

process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);

start();
