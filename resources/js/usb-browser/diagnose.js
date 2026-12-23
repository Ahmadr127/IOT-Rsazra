// What a new board prints while it joins Wi-Fi and logs in to the server (see
// networkWorker and ensureMqtt in firmware/src/main.cpp), turned into how far
// it got. The texts the admin reads are made in app/Support/BoardDiagnosis.php.

// "[MQTT] Gagal terhubung ke <server>: <reason> (error=E, return code=N)".
// 4 and 5: the broker does not accept the login. The return code is the one of
// the last answer, so it only counts when this try was answered (-10, denied).
const DENIED = '-10';
const LOGIN_REFUSED = ['4', '5'];

/**
 * { problem, reason, server } for a line that tells something, else undefined.
 * Not anchored to the start: the board's sensor lines can run into these.
 */
export function diagnose(line) {
    let found = line.match(/\[WiFi\] Belum terhubung \((\w+)\)/);
    if (found) return { problem: 'wifi', reason: found[1], server: null };
    if (line.includes('[WiFi] Terhubung.')) return { problem: 'joined', reason: null, server: null };
    found = line.match(/\[MQTT\] Gagal terhubung ke (\S+:\d+).*\(error=(-?\d+), return code=(-?\d+)\)/);
    if (found) return { problem: found[2] === DENIED && LOGIN_REFUSED.includes(found[3]) ? 'login' : 'server', reason: null, server: found[1] };
    found = line.match(/\[MQTT\] Terhubung ke lobby (\S+:\d+)\./);
    if (found) return { problem: 'online', reason: null, server: found[1] };
    return undefined;
}
