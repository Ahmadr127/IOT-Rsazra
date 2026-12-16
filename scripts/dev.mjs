// Menjalankan semua proses server dalam satu jendela:
//   web (php artisan serve), reverb, mqtt (mqtt:listen, restart otomatis), usb (usb:watch)
//
//   node scripts/dev.mjs                 (atau: composer dev, atau double-click start.bat)
//   node scripts/dev.mjs --port=8001     port website (bawaan 8001)
//   node scripts/dev.mjs --vite          ikut jalankan `npm run dev`
//   node scripts/dev.mjs --no-usb        tanpa usb:watch
//   node scripts/dev.mjs --yes           jangan bertanya kalau pemeriksaan awal gagal
//
// Ctrl+C menghentikan semuanya. Ketik `rs` lalu Enter untuk restart mqtt:listen.

import concurrently from 'concurrently';
import { execSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { createConnection } from 'node:net';
import { createInterface } from 'node:readline/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
process.chdir(root);

const argv = process.argv.slice(2);
const flag = (name) => argv.includes(`--${name}`);
const option = (name, fallback) => {
    const found = argv.find((a) => a.startsWith(`--${name}=`));
    return found ? found.slice(name.length + 3) : fallback;
};

const env = readEnv(join(root, '.env'));
const webPort = Number(option('port', process.env.IOT_PORT || 8001));
const dbHost = env.DB_HOST || '127.0.0.1';
const dbPort = Number(env.DB_PORT || 5432);
const mqttHost = env.MQTT_HOST || '127.0.0.1';
const mqttPort = Number(env.MQTT_PORT || 1883);
const reverbPort = Number(env.REVERB_SERVER_PORT || env.REVERB_PORT || 8080);

function readEnv(file) {
    const values = {};
    if (!existsSync(file)) {
        return values;
    }
    for (const line of readFileSync(file, 'utf8').split(/\r?\n/)) {
        const match = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/);
        if (match) {
            values[match[1]] = match[2].replace(/^(["'])(.*)\1$/, '$2');
        }
    }
    return values;
}

function portOpen(host, port, timeoutMs = 1500) {
    return new Promise((resolve) => {
        const socket = createConnection({ host, port });
        const done = (open) => {
            socket.destroy();
            resolve(open);
        };
        socket.setTimeout(timeoutMs, () => done(false));
        socket.once('connect', () => done(true));
        socket.once('error', () => done(false));
    });
}

function laragonRunning() {
    if (process.platform !== 'win32') {
        return true;
    }
    try {
        return /laragon\.exe/i.test(execSync('tasklist /FI "IMAGENAME eq laragon.exe" /NH', { encoding: 'utf8' }));
    } catch {
        return true; // tidak bisa diperiksa: anggap aman
    }
}

async function preflight() {
    const warnings = [];
    const blockers = [];

    if (!laragonRunning()) {
        warnings.push('Laragon belum berjalan. Buka Laragon lalu klik "Start All".');
    }
    if (!(await portOpen(dbHost, dbPort))) {
        warnings.push(`PostgreSQL tidak bisa dihubungi di ${dbHost}:${dbPort}. Nyalakan PostgreSQL di Laragon (port ${dbPort}).`);
    }
    if (!(await portOpen(mqttHost, mqttPort))) {
        warnings.push(`Broker MQTT (Mosquitto) tidak bisa dihubungi di ${mqttHost}:${mqttPort}. Cek service "mosquitto" di Windows Services.`);
    }
    if (await portOpen('127.0.0.1', webPort)) {
        blockers.push(`Port ${webPort} sudah dipakai. Website mungkin sudah berjalan di jendela lain; tutup dulu, atau pakai --port=<lain>.`);
    }
    if (await portOpen('127.0.0.1', reverbPort)) {
        blockers.push(`Port ${reverbPort} (Reverb) sudah dipakai. Reverb mungkin sudah berjalan di jendela lain; tutup dulu.`);
    }

    for (const text of blockers) {
        console.error(`\x1b[31m[x] ${text}\x1b[0m`);
    }
    for (const text of warnings) {
        console.warn(`\x1b[33m[!] ${text}\x1b[0m`);
    }
    if (blockers.length) {
        process.exit(1);
    }
    if (warnings.length && !flag('yes') && process.stdin.isTTY) {
        const rl = createInterface({ input: process.stdin, output: process.stdout });
        const answer = await rl.question('Tetap lanjut? (y/N) ');
        rl.close();
        if (!/^y/i.test(answer.trim())) {
            process.exit(1);
        }
    }
    if (!warnings.length) {
        console.log(`\x1b[32m[ok] Laragon, PostgreSQL ${dbPort} dan MQTT ${mqttPort} siap.\x1b[0m`);
    }
}

await preflight();

const commands = [
    { name: 'web', command: `php artisan serve --host=0.0.0.0 --port=${webPort}`, prefixColor: '#93c5fd' },
    { name: 'reverb', command: 'php artisan reverb:start', prefixColor: '#c4b5fd' },
    { name: 'mqtt', command: 'node scripts/restart-on-change.mjs php artisan mqtt:listen', prefixColor: '#fb7185' },
];
if (!flag('no-usb')) {
    commands.push({ name: 'usb', command: 'php artisan usb:watch', prefixColor: '#fdba74' });
}
if (flag('vite')) {
    commands.push({ name: 'vite', command: 'npm run dev', prefixColor: '#86efac' });
}

console.log(`\nWebsite: http://127.0.0.1:${webPort}`);
console.log('Ctrl+C = hentikan semua. Ketik "rs" lalu Enter = restart mqtt:listen.\n');

const { result } = concurrently(commands, {
    prefix: 'name',
    killOthersOn: ['failure', 'success'],
    handleInput: true,
    defaultInputTarget: 'mqtt',
});

result.then(
    () => process.exit(0),
    () => process.exit(1),
);
