<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Device extends Model
{
    protected $fillable = [
        'identifier',
        'name',
        'device_type',
        'location',
        'description',
        'is_enabled',
        'api_token_hash',
    ];

    protected $hidden = [
        'api_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'last_seen_at' => 'datetime',
            'live_temperature_in' => 'float',
            'live_temperature_out' => 'float',
            'live_delta' => 'float',
            'live_at' => 'datetime',
            'abnormal_since' => 'datetime',
            'normal_since' => 'datetime',
            'fault_since' => 'datetime',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeviceEvent::class);
    }

    public function latestEvent(): HasOne
    {
        return $this->hasOne(DeviceEvent::class)->latestOfMany('received_at');
    }

    public function readings(): HasMany
    {
        return $this->hasMany(DeviceReading::class);
    }

    public function latestReading(): HasOne
    {
        return $this->hasOne(DeviceReading::class)->latestOfMany('recorded_at');
    }

    /**
     * The most recent condition, from whichever arrived last: the live
     * reading or an event. Null when the device has sent neither.
     *
     * @return array{state: string, temperature_in: ?float, temperature_out: ?float, delta: ?float, at: \Illuminate\Support\Carbon}|null
     */
    public function currentCondition(): ?array
    {
        $event = $this->latestEvent;

        if ($this->live_at && (! $event || $this->live_at->gte($event->received_at))) {
            return [
                'state' => $this->live_state,
                'temperature_in' => $this->live_temperature_in,
                'temperature_out' => $this->live_temperature_out,
                'delta' => $this->live_delta,
                'at' => $this->live_at,
            ];
        }

        return $event
            ? $event->only(['state', 'temperature_in', 'temperature_out', 'delta']) + ['at' => $event->received_at]
            : null;
    }

    public function isOnline(): bool
    {
        return $this->is_enabled
            && $this->connection_status !== 'offline'
            && $this->last_seen_at !== null
            && $this->last_seen_at->greaterThanOrEqualTo(
                now()->subSeconds(max(1, (int) app(\App\Services\Settings::class)->get('online_timeout_seconds')))
            );
    }
}
