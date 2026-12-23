// Talking to a board over Web Serial (115200 baud), with the same lines the USB
// agent uses (see the header of firmware/src/main.cpp):
//   AZRA?          -> AZRA:{mac, fw, configured, adopted, device_id, code, wifi_ssid}
//   AZRA-SET:{..}  -> AZRA-OK:{same} and a restart, or AZRA-ERR:<reason>

// USB-serial chips found on ESP32 boards (vendor ID -> name). The browser's port
// chooser lists only these, like the USB agent does.
const CHIPS = { 0x10c4: 'CP210x', 0x1a86: 'CH340', 0x0403: 'FTDI', 0x303a: 'ESP USB' };
export const USB_FILTERS = Object.keys(CHIPS).map((id) => ({ usbVendorId: Number(id) }));

const BAUD = 115200;
// What the ESP32 itself prints when its flash holds no program.
const NO_FIRMWARE = /^(invalid header: 0x|flash read err)/;

/** An error whose message is meant for the admin on the page. */
export class UserError extends Error {}

export class UnpluggedError extends UserError {
    constructor() {
        super('Kabel USB terlepas. Colok lagi papannya, lalu ulangi.');
    }
}

export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

export function chipName(port) {
    return CHIPS[port.getInfo().usbVendorId] ?? 'USB';
}

/**
 * Opens the port. Another program, or this page a moment ago, may still hold it
 * for a few seconds. On Windows opening restarts most boards; they answer again
 * within about two seconds.
 */
export async function openPort(port, baudRate = BAUD) {
    for (let tries = 10; ; tries--) {
        try {
            await port.open({ baudRate, bufferSize: 4096 });
            return;
        } catch (error) {
            if (port.connected === false) throw new UnpluggedError();
            if (tries <= 1) {
                throw new UserError('Port USB sedang dipakai program lain (Serial Monitor, PuTTY, agent USB, atau tab lain). Tutup dulu, lalu coba lagi.', { cause: error });
            }
            await sleep(700);
        }
    }
}

/**
 * Restarts the board: RTS pulls its reset pin (EN) low. DTR stays off, because
 * DTR alone pulls BOOT low, and a board that starts with BOOT low goes into
 * flash mode instead of running its program.
 */
export async function restart(port) {
    await port.setSignals({ dataTerminalReady: false, requestToSend: true });
    await sleep(100);
    await port.setSignals({ dataTerminalReady: false, requestToSend: false });
}

/** An open port, read line by line. */
class SerialLine {
    constructor(port) {
        this.port = port;
        this.lines = [];
        this.partial = '';
        this.closing = false;
        this.lost = false;
        this.wake = () => {};
        this.reading = this.read();
    }

    async read() {
        const decoder = new TextDecoder();
        while (this.port.readable && !this.closing) {
            this.reader = this.port.readable.getReader();
            try {
                for (;;) {
                    const { value, done } = await this.reader.read();
                    if (done) break;
                    this.receive(decoder.decode(value, { stream: true }));
                }
            } catch {
                // Noise on the line (framing, break, overrun): the port has a fresh
                // stream. Unplugged: it has none, and the loop ends.
            } finally {
                this.reader.releaseLock();
            }
        }
        this.lost = !this.closing;
        this.wake();
    }

    receive(text) {
        const parts = (this.partial + text).split('\n');
        this.partial = parts.pop().slice(-2048);
        this.lines.push(...parts.map((line) => line.trim()));
        this.wake();
    }

    /** The next line, or undefined when none came within `ms`. */
    async nextLine(ms) {
        if (!this.lines.length && !this.lost) {
            await Promise.race([new Promise((resolve) => { this.wake = resolve; }), sleep(ms)]);
        }
        return this.lines.shift();
    }

    async send(text) {
        const writer = this.port.writable?.getWriter();
        if (!writer) throw new UnpluggedError();
        try {
            await writer.write(new TextEncoder().encode(`\n${text}\n`));
        } catch {
            throw new UnpluggedError();
        } finally {
            writer.releaseLock();
        }
    }

    /**
     * Sends `text` again and again (the board may still be starting) until
     * `answer(line)` returns something for a line it prints. Undefined when the
     * time is up.
     */
    async ask(text, answer, { seconds, every }) {
        const end = Date.now() + seconds * 1000;
        let sentAt = 0;
        while (Date.now() < end) {
            if (Date.now() - sentAt >= every * 1000) {
                sentAt = Date.now();
                await this.send(text);
            }
            const line = await this.nextLine(100);
            if (line === undefined) {
                if (this.lost) throw new UnpluggedError();
                continue;
            }
            const result = answer(line);
            if (result !== undefined) return result;
        }
        return undefined;
    }

    async close() {
        this.closing = true;
        await this.reader?.cancel().catch(() => {});
        await this.reading;
        await this.port.close().catch(() => {});
    }
}

async function openLine(port) {
    await openPort(port);
    return new SerialLine(port);
}

async function withLine(port, task) {
    const line = await openLine(port);
    try {
        return await task(line);
    } finally {
        await line.close();
    }
}

/** The JSON after `prefix`; undefined for any other line, or one garbled on the way. */
function parseAnswer(line, prefix) {
    if (!line.startsWith(prefix)) return undefined;
    try {
        return JSON.parse(line.slice(prefix.length)) ?? undefined;
    } catch {
        return undefined;
    }
}

/** Asks the board who it is. Null = no Azra firmware answers. */
export function readBoard(port) {
    return withLine(port, async (line) => {
        const answer = (text) => (NO_FIRMWARE.test(text) ? null : parseAnswer(text, 'AZRA:'));
        const hello = await line.ask('AZRA?', answer, { seconds: 3, every: 0.7 });
        if (hello !== undefined) return hello;
        // Perhaps left in flash mode by an install that broke off: restart it, ask once more.
        await restart(port);
        return (await line.ask('AZRA?', answer, { seconds: 4, every: 0.7 })) ?? null;
    });
}

/**
 * Sends Wi-Fi, server and lobby password. The board stores them, says who it is,
 * and restarts. The port stays open in `line`, for watchLog(): opening it again
 * would restart most boards once more.
 */
export async function sendSettings(port, settings) {
    const line = await openLine(port);
    try {
        const hello = await line.ask(`AZRA-SET:${JSON.stringify(settings)}`, (text) => {
            // "JSON tidak valid" is a line garbled on the way; the next one gets through.
            if (text.startsWith('AZRA-ERR:') && !text.includes('JSON')) {
                throw new UserError(`Papan menolak pengaturan: ${text.slice(9)}`);
            }
            return parseAnswer(text, 'AZRA-OK:');
        }, { seconds: 30, every: 2 });
        if (!hello) {
            throw new UserError('Papan tidak menjawab lewat USB. Tekan tombol EN/RST di papan, lalu coba lagi.');
        }
        return { hello, line };
    } catch (error) {
        await line.close();
        throw error;
    }
}

/**
 * Hands every line the board prints to `onLine`, until the returned stop() is
 * called or the board is unplugged. `line` = a port that is open already. A port
 * that cannot be opened is no error: the log only explains, nothing needs it.
 */
export function watchLog(port, onLine, line = null) {
    let stopped = false;
    const watching = (async () => {
        try {
            line ??= await openLine(port);
        } catch {
            return;
        }
        while (!stopped) {
            const text = await line.nextLine(500);
            if (text !== undefined) onLine(text);
            else if (line.lost) break;
        }
        await line.close();
    })();
    return () => {
        stopped = true;
        return watching;
    };
}
