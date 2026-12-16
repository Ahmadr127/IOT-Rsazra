<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// Tells open pages that a device sent something new. Replaces the Reverb
// WebSocket: changes are written to the live_updates table, and the browser
// (layouts/partials/live-feed) polls GET /live every few seconds over the
// normal website port, so no extra port or process is needed.
//
// Message kinds, as before: "reading" (new values, filled in without a page
// request), "status" / "event" / "alarm" (page re-fetches its live parts),
// "lobby" (only the page listing waiting boards re-fetches).
class LiveFeed
{
    // Rows kept; older ones are deleted now and then. A page that falls
    // further behind than this (e.g. a laptop waking from sleep) just
    // re-fetches its live parts once.
    public const KEEP_ROWS = 2000;

    // At most this many rows answered at once; more means "re-fetch".
    public const MAX_MESSAGES = 500;

    public static function notify(Device $device, string $kind, array $live = []): void
    {
        self::push($device->identifier, $kind, $live);
    }

    // The adoption lobby changed; only the page listing waiting boards reloads.
    public static function notifyLobby(string $kind = 'status'): void
    {
        self::push('', 'lobby', ['change' => $kind]);
    }

    // A failure here must never make ingest or a page action fail.
    public static function push(string $identifier, string $kind, array $live = []): void
    {
        try {
            $id = DB::table('live_updates')->insertGetId([
                'identifier' => $identifier,
                'kind' => $kind,
                'live' => $live === [] ? null : json_encode($live),
                'created_at' => now(),
            ]);
            if ($id % 200 === 0) {
                DB::table('live_updates')->where('id', '<=', $id - self::KEEP_ROWS)->delete();
            }
        } catch (Throwable $e) {
            Log::warning('Live update failed: '.$e->getMessage());
        }
    }

    /**
     * What a page polling with ?after=$after needs: the newest id (seq) and
     * the messages after $after, readings collapsed to the newest per device.
     * $after null = first poll: only seq. resync = the page missed messages
     * (fell too far behind, or the table was emptied) and should re-fetch.
     *
     * @return array{seq: int, messages: list<array{identifier: string, kind: string, live: array<string, mixed>|null}>, resync: bool}
     */
    public static function since(?int $after): array
    {
        $seq = (int) DB::table('live_updates')->max('id');
        if ($after === null || $after === $seq) {
            return ['seq' => $seq, 'messages' => [], 'resync' => false];
        }
        if ($after > $seq) {
            return ['seq' => $seq, 'messages' => [], 'resync' => true];
        }

        $rows = DB::table('live_updates')
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::MAX_MESSAGES + 1)
            ->get(['id', 'identifier', 'kind', 'live']);
        // Pruning deletes from the oldest row up, so if no row at or before
        // $after is left, rows after it may be gone too. (Ids can skip, so a
        // gap between ids alone proves nothing.)
        $pruned = $after > 0 && ! DB::table('live_updates')->where('id', '<=', $after)->exists();
        if ($rows->count() > self::MAX_MESSAGES || $pruned) {
            return ['seq' => $seq, 'messages' => [], 'resync' => true];
        }

        // Only the newest reading of each device matters to a page.
        $lastReading = [];
        foreach ($rows as $row) {
            if ($row->kind === 'reading') {
                $lastReading[$row->identifier] = $row->id;
            }
        }
        $messages = [];
        foreach ($rows as $row) {
            if ($row->kind === 'reading' && $lastReading[$row->identifier] !== $row->id) {
                continue;
            }
            $messages[] = [
                'identifier' => $row->identifier,
                'kind' => $row->kind,
                'live' => $row->live === null ? null : json_decode($row->live, true),
            ];
        }

        return ['seq' => (int) $rows->last()->id, 'messages' => $messages, 'resync' => false];
    }
}
