<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceReading extends Model
{
    // Readings arrive every few seconds; older ones are pruned on write.
    public const RETENTION_DAYS = 3;

    public $timestamps = false;

    protected $fillable = [
        'state',
        'temperature_in',
        'temperature_out',
        'delta',
        'values',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'temperature_in' => 'float',
            'temperature_out' => 'float',
            'delta' => 'float',
            'values' => 'array',
            'recorded_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
