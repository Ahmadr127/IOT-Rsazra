<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// A board in the broker lobby that announced itself and waits to be adopted.
class PendingDevice extends Model
{
    public $timestamps = false;

    /** Lobby entries kept at most; further unknown boards are ignored. */
    public const MAX_WAITING = 50;

    /** Entries not heard from for this long are removed. */
    public const FORGET_AFTER_HOURS = 24;

    protected $fillable = [
        'claim', 'mac_address', 'code', 'firmware_version', 'hardware', 'ignored', 'first_seen_at', 'last_seen_at',
    ];

    protected $hidden = ['claim'];

    protected function casts(): array
    {
        return [
            'hardware' => 'array',
            'ignored' => 'boolean',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** Device record this board belonged to before (same MAC), if any. */
    public function previousDevice(): ?Device
    {
        return Device::query()->where('mac_address', $this->mac_address)->first();
    }

    /** @return list<array{rom: string, t: ?float}> */
    public function probes(): array
    {
        return $this->hardware['probes'] ?? [];
    }
}
