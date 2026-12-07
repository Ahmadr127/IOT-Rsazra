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
        'temperature_in',
        'temperature_out',
        'delta',
        'details',
        'values',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'temperature_in' => 'float',
            'temperature_out' => 'float',
            'delta' => 'float',
            'values' => 'array',
            'received_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
