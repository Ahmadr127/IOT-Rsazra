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
