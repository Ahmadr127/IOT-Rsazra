<?php

namespace App\Models;

use App\Services\Settings;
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
            'rule_temp_high' => 'float',
            'rule_delta_min' => 'float',
            'rule_confirm_seconds' => 'integer',
            'rule_clear_seconds' => 'integer',
            'rule_online_timeout_seconds' => 'integer',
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

    /** Rule keys a device may override; each maps to a rule_* column. */
    public const RULE_KEYS = ['temp_high', 'delta_min', 'confirm_seconds', 'clear_seconds', 'online_timeout_seconds'];

    /**
     * The detection rules for this device: its own value where set,
     * otherwise the default from the Settings page.
     *
     * @return array{temp_high: float, delta_min: float, confirm_seconds: int, clear_seconds: int, online_timeout_seconds: int}
     */
    public function rules(): array
    {
        $defaults = app(Settings::class)->all();
        $rules = [];
        foreach (self::RULE_KEYS as $key) {
            $value = $this->getAttribute("rule_{$key}") ?? $defaults[$key];
            $rules[$key] = in_array($key, ['temp_high', 'delta_min'], true) ? (float) $value : (int) $value;
        }

        return $rules;
    }

    /** @return list<string> rule keys this device sets itself */
    public function customRuleKeys(): array
    {
        return array_values(array_filter(self::RULE_KEYS, fn ($key) => $this->getAttribute("rule_{$key}") !== null));
    }

    public function isOnline(): bool
    {
        return $this->is_enabled
            && $this->connection_status !== 'offline'
            && $this->last_seen_at !== null
            && $this->last_seen_at->greaterThanOrEqualTo(
                now()->subSeconds(max(1, $this->rules()['online_timeout_seconds']))
            );
    }
}
