// Writes the firmware to an ESP32 over Web Serial, with Espressif's esptool-js.

import { ESPLoader, Transport } from 'esptool-js';
import { md5 } from 'js-md5';
import { openPort, restart, sleep, UnpluggedError, UserError } from './serial';

const FLASH_BAUD = 460800; // esptool-js goes back to 115200 by itself when a board cannot follow

class BoardTransport extends Transport {
    async connect(baudRate) {
        await openPort(this.device, baudRate);
        this.baudrate = baudRate;
    }
}

function forAdmin(error) {
    if (error instanceof UserError) return error;
    const text = error?.message ?? String(error);
    return new UserError(text.includes('Failed to connect')
        ? 'Papan tidak mau masuk mode tulis. Tahan tombol BOOT di papan, klik lagi, dan lepas setelah persentase berjalan.'
        : `Gagal menulis firmware (${text}). Coba lagi; kalau tetap gagal, ganti kabel atau port USB-nya.`, { cause: error });
}

/**
 * Writes `image` (bootloader, partitions and program in one file) from address
 * 0, checks it, and starts it. This wipes the board's stored Wi-Fi and login.
 *
 * approve(mac)          called before anything is written; throwing stops it
 * onStep(step, percent) step: connect, erase, write or verify
 * log(text)             esptool's own output
 *
 * Returns the MAC address read from the chip.
 */
export async function writeFirmware(port, image, { erase, approve, onStep, log }) {
    const transport = new BoardTransport(port);
    const loader = new ESPLoader({
        transport,
        baudrate: FLASH_BAUD,
        terminal: { clean() {}, write: log, writeLine: log },
    });

    async function write() {
        try {
            onStep('connect');
            await loader.main();
            if (loader.chip.CHIP_NAME !== 'ESP32') {
                throw new UserError(`Papan ini ${loader.chip.CHIP_NAME}; firmware-nya hanya untuk ESP32 biasa.`);
            }
            const mac = (await loader.chip.readMac(loader)).toUpperCase();
            await approve(mac);
            onStep(erase ? 'erase' : 'write', 0);
            await loader.writeFlash({
                fileArray: [{ data: image, address: 0 }],
                flashMode: 'keep',
                flashFreq: 'keep',
                flashSize: 'keep',
                eraseAll: erase,
                compress: true,
                calculateMD5Hash: (data) => md5(data),
                reportProgress: (file, written, total) => onStep(written < total ? 'write' : 'verify', (100 * written) / total),
            });
            return mac;
        } catch (error) {
            throw forAdmin(error);
        } finally {
            // esptool-js's own hard reset never pulls the reset pin low, so not loader.after().
            await restart(port).catch(() => {});
            await Promise.race([transport.disconnect().catch(() => {}), sleep(3000)]);
        }
    }

    // Unplugged, esptool-js would keep waiting for an answer: up to two minutes while erasing.
    let onDisconnect;
    const unplugged = new Promise((resolve, reject) => {
        onDisconnect = () => reject(new UnpluggedError());
        port.addEventListener('disconnect', onDisconnect);
    });
    try {
        return await Promise.race([write(), unplugged]);
    } finally {
        port.removeEventListener('disconnect', onDisconnect);
    }
}
