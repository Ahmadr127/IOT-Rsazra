<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceEvent extends Model
{
    public const TYPES = ['ALARM', 'NORMAL', 'SENSOR_FAULT', 'HEARTBEAT'];

    public const STATES = ['NORMAL', 'ALARM', 'SENSOR_FAULT'];

    public $timestamps = false;

    protected $fillable = [
        'event_type',
        'state',
        'temperature_in',
        'temperature_out',
        'delta',
        'details',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'temperature_in' => 'float',
            'temperature_out' => 'float',
            'delta' => 'float',
            'received_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
