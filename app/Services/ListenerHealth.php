<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

// Whether `mqtt:listen` is running and connected to the broker. The listener
// writes a heartbeat while connected; when it stops, devices going quiet is
// not their fault, so pages say "server" instead of blaming them.
class ListenerHealth
{
    private const ALIVE_KEY = 'mqtt-listener.alive-at';

    private const CONNECTED_KEY = 'mqtt-listener.connected-at';

    public const BEAT_SECONDS = 10;

    public const DOWN_AFTER_SECONDS = 60;

    private const STOPPED_KEY = 'mqtt-listener.stopped-at';

    private const VERSION_KEY = 'mqtt-listener.code-version';

    /**
     * Raise when the listener's work changes (new topics, new background
     * checks). The listener is long-running and keeps the code it started
     * with; pages compare this number with the one it reports, so "restart
     * mqtt:listen" is shown instead of features silently not working.
     * 2 = "Pasang & daftarkan" auto-registration.
     * 3 = ALARM uses the sensor type's limits when a sensor has none.
     * 4 = ALARM limits inherit per field (own bottom + type top, or the reverse).
     * 5 = registration probation.
     * 6 = "Pasang & daftarkan" registers with the location typed on the click.
     * 7 = unstable analog sensors are SENSOR_FAULT; probation needs a steady sensor.
     * 8 = SIMS integration (setup sent again from /info, last attempt stored).
     * 9 = SIMS setup version fits 31 bits (firmware 2.5.0 read larger ones as 0).
     * 13 = "Pasang & daftarkan" flashed by the admin's browser (no agent).
     * 14 = says why a new board does not show up; keeps the lobby login working.
     */
    public const CODE_VERSION = 14;

    /** The listener (re)connected; remember when it was last heard before. */
    public static function connected(): void
    {
        $before = Cache::get(self::ALIVE_KEY);
        if ($before) {
            Cache::forever(self::STOPPED_KEY, $before);
        }
        Cache::forever(self::CONNECTED_KEY, now()->getTimestamp());
        self::beat();
    }

    /**
     * True when the listener was not receiving while this device went quiet:
     * it stopped (last beat) no later than shortly after the device's last
     * message, and came back after it.
     */
    public static function wasDownAt(Carbon $deviceLastSeen): bool
    {
        $back = self::connectedAt();
        $stopped = Cache::get(self::STOPPED_KEY);

        return $back !== null && $stopped !== null
            && $back->gt($deviceLastSeen)
            && $stopped <= $deviceLastSeen->getTimestamp() + self::BEAT_SECONDS + 5;
    }

    public static function beat(): void
    {
        Cache::forever(self::ALIVE_KEY, now()->getTimestamp());
        Cache::forever(self::VERSION_KEY, self::CODE_VERSION);
    }

    /**
     * True when the listener is running but started from older code than
     * the website has now (it was not restarted after an update). A listener
     * from before CODE_VERSION existed reports nothing, which counts as old.
     */
    public static function isOutdated(): bool
    {
        return once(fn () => self::aliveAt() !== null && ! self::isDown()
            && (int) Cache::get(self::VERSION_KEY, 0) < self::CODE_VERSION);
    }

    public static function aliveAt(): ?Carbon
    {
        $ts = Cache::get(self::ALIVE_KEY);

        return $ts ? Carbon::createFromTimestamp($ts) : null;
    }

    /** When the listener last (re)connected to the broker. */
    public static function connectedAt(): ?Carbon
    {
        $ts = Cache::get(self::CONNECTED_KEY);

        return $ts ? Carbon::createFromTimestamp($ts) : null;
    }

    /**
     * True when the listener was seen before and has stopped beating. Never
     * true before its first run, so a fresh install shows no false alarm.
     */
    public static function isDown(): bool
    {
        // Asked once per badge; one cache read per request is enough.
        return once(function () {
            $alive = self::aliveAt();

            return $alive !== null && $alive->lt(now()->subSeconds(self::DOWN_AFTER_SECONDS));
        });
    }
}
