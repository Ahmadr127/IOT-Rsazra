// Writes the firmware to an ESP32 over Web Serial, with Espressif's esptool-js.

import { ESPLoader, Transport } from 'esptool-js';
import { md5 } from 'js-md5';
import { openPort, restart, sleep, UnpluggedError, UserError } from './serial';

// The speed the ESP32 starts at. A faster one means closing and opening the port,
// which restarts most boards on Windows and throws the connection away.
const BAUD = 115200;

// The image is written in parts, each checked on its own, so that one disturbed
// byte on the cable costs one part and not the whole install.
const PART_SIZE = 0x10000; // one erase block of the flash
const PART_TRIES = 4;

class BoardTransport extends Transport {
    async connect(baudRate) {
        await openPort(this.device, baudRate);
        this.baudrate = baudRate;
    }

    async disconnect() {
        await Promise.race([super.disconnect().catch(() => {}), sleep(3000)]);
    }
}

const cannotConnect = (error) => String(error?.message ?? error).includes('Failed to connect');

function forAdmin(error) {
    if (error instanceof UserError) return error;
    const text = error?.message ?? String(error);
    return new UserError(cannotConnect(error)
        ? 'Papan tidak mau masuk mode tulis. Tahan tombol BOOT di papan, klik lagi, dan lepas setelah persentase berjalan.'
        : `Gagal menulis firmware (${text}). Coba lagi; kalau tetap gagal, ganti kabel atau port USB-nya.`, { cause: error });
}

/**
 * Writes `image` (bootloader, partitions and program in one file) from address
 * 0, checks it, and starts it. This wipes the board's stored Wi-Fi and login.
 *
 * approve(mac)          called before anything is written; throwing stops it
 * onStep(step, percent) step: connect, erase, write, retry or verify
 * log(text)             esptool's own output
 *
 * Returns the MAC address read from the chip.
 */
export async function writeFirmware(port, image, { erase, approve, onStep, log }) {
    const transport = new BoardTransport(port);
    const loader = new ESPLoader({
        transport,
        baudrate: BAUD,
        terminal: { clean() {}, write: log, writeLine: log },
    });
    // esptool-js sends a block again when its answer is lost. The board has often
    // stored that block already; getting it twice breaks the compressed stream
    // ("status 199"). writeParts() starts the part over instead.
    loader.WRITE_BLOCK_ATTEMPTS = 1;
    let unplugged = false;

    /** Runs `task`; after a disturbance `recover` runs first, then `task` again. */
    async function persist(task, recover) {
        for (let tries = PART_TRIES, failed = false; ; tries--) {
            try {
                if (failed) await recover();
                return await task();
            } catch (error) {
                if (unplugged || tries <= 1 || error instanceof UserError || cannotConnect(error)) throw error;
                log(`${error?.message ?? error} Trying again.`);
                failed = true;
            }
        }
    }

    /** Restarts the board into flash mode, whatever state the disturbance left it in. */
    async function reconnect() {
        onStep('retry');
        await transport.disconnect();
        loader.IS_STUB = false;
        await loader.connect('default_reset', 7, false);
        await loader.runStub();
    }

    async function writeParts() {
        for (let address = 0; address < image.length; address += PART_SIZE) {
            const data = image.slice(address, address + PART_SIZE);
            await persist(() => loader.writeFlash({
                fileArray: [{ data, address }],
                flashMode: 'keep',
                flashFreq: 'keep',
                flashSize: 'keep',
                eraseAll: false,
                compress: true,
                calculateMD5Hash: (part) => md5(part),
                reportProgress: (file, written, total) => {
                    const done = address + (data.length * written) / total;
                    onStep(done < image.length ? 'write' : 'verify', (100 * done) / image.length);
                },
            }), reconnect);
        }
    }

    async function write() {
        try {
            onStep('connect');
            await persist(() => loader.main(), () => transport.disconnect());
            if (loader.chip.CHIP_NAME !== 'ESP32') {
                throw new UserError(`Papan ini ${loader.chip.CHIP_NAME}; firmware-nya hanya untuk ESP32 biasa.`);
            }
            const mac = (await loader.chip.readMac(loader)).toUpperCase();
            await approve(mac);
            if (erase) {
                onStep('erase', 0);
                await persist(() => loader.eraseFlash(), reconnect);
            }
            await writeParts();
            return mac;
        } catch (error) {
            throw forAdmin(error);
        } finally {
            // esptool-js's own hard reset never pulls the reset pin low, so not loader.after().
            await restart(port).catch(() => {});
            await transport.disconnect();
        }
    }

    // Unplugged, esptool-js would keep waiting for an answer: up to two minutes while erasing.
    let onDisconnect;
    const disconnected = new Promise((resolve, reject) => {
        onDisconnect = () => {
            unplugged = true;
            reject(new UnpluggedError());
        };
        port.addEventListener('disconnect', onDisconnect);
    });
    try {
        return await Promise.race([write(), disconnected]);
    } finally {
        port.removeEventListener('disconnect', onDisconnect);
    }
}
