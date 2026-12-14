<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'event_type',
        'state',
        'details',
        'values',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'values' => 'array',
            'received_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function isAlarm(): bool
    {
        return $this->event_type === 'ALARM';
    }

    public function isAcknowledged(): bool
    {
        return $this->acknowledged_at !== null;
    }

    /** "Sudah ditangani": records who and when; a second click keeps the first record. */
    public function acknowledge(User $user): void
    {
        if ($this->isAcknowledged()) {
            return;
        }
        $this->forceFill([
            'acknowledged_at' => now(),
            'acknowledged_by' => $user->id,
            'acknowledged_by_name' => $user->display_name,
        ])->save();
    }
}
