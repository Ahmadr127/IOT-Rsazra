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

    /**
     * A waiting board says hello every 30 s. One not heard from for longer
     * is off, unplugged, or was installed again (new claim, new entry):
     * it cannot be registered, or the login would go to a board that is
     * not there (and the sensors shown would be stale).
     */
    public const ACTIVE_SECONDS = 90;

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

    public function isActive(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gte(now()->subSeconds(self::ACTIVE_SECONDS));
    }

    /** Device record this board belonged to before (same MAC), if any. */
    public function previousDevice(): ?Device
    {
        return Device::query()->where('mac_address', $this->mac_address)->first();
    }

    /** Why this board's last registration was cancelled (RegistrationProbation), if recent. */
    public function cancellation(): ?RegistrationCancellation
    {
        return RegistrationCancellation::forMac($this->mac_address);
    }

    /** @return list<array{rom: string, t: ?float}> */
    public function probes(): array
    {
        return $this->hardware['probes'] ?? [];
    }
}
