<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One "Pasang & daftarkan" click: flash the board on a port, then register it
// under the typed name and location when it appears in the lobby (see App\Services\Usb\UsbInstalls).
class UsbInstallIntent extends Model
{
    // "checking": registered, on probation until a sensor sends a valid value
    // (App\Services\RegistrationProbation); cancelled = failed on step register.
    public const OPEN = ['flashing', 'waiting', 'detecting', 'checking'];

    protected $fillable = [
        'usb_agent_id', 'port', 'name', 'location', 'user_id', 'status', 'failed_step', 'message',
        'mac_address', 'code', 'claim', 'device_id', 'flashed_at', 'lobby_seen_at', 'finished_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'flashed_at' => 'datetime',
            'lobby_seen_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(UsbAgent::class, 'usb_agent_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** Flashed by an admin's browser instead of a USB agent. */
    public function isFromBrowser(): bool
    {
        return (bool) $this->agent?->isBrowser();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }
}
