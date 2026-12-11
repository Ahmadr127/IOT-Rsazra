<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// The last cancelled registration of a board (by MAC), shown on its row in
// "Perangkat baru menunggu" (see App\Services\RegistrationProbation).
class RegistrationCancellation extends Model
{
    public $timestamps = false;

    /** Shown this long; the board is usually fixed and registered again by then. */
    public const KEEP_HOURS = 24;

    protected $fillable = ['mac_address', 'device_name', 'reason', 'cancelled_at'];

    protected function casts(): array
    {
        return ['cancelled_at' => 'datetime'];
    }

    public static function forMac(?string $mac): ?self
    {
        return $mac === null ? null : self::query()
            ->where('mac_address', strtoupper($mac))
            ->where('cancelled_at', '>=', now()->subHours(self::KEEP_HOURS))
            ->first();
    }
}
