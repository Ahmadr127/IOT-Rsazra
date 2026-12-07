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
        'rule_temp_high',
        'rule_delta_min',
        'rule_confirm_seconds',
        'rule_clear_seconds',
        'rule_online_timeout_seconds',
        'profile',
        'reading_interval_ms',
        'onewire_pin',
    ];

    protected $hidden = [
        'api_token_hash',
        'adoption_claim',
    ];

    /** Same as the column defaults, so a new model knows them before it is reloaded. */
    protected $attributes = [
        'profile' => 'ac_temperature',
        'config_version' => 0,
        'reading_interval_ms' => 2000,
        'onewire_pin' => 4,
        'release_pending' => false,
    ];

    /**
     * What a device measures; decides its channels and detection rules.
     * ac_temperature: two DS18B20 probes judged together (inlet limit, ΔT).
     * sensors:        1–8 sensors of any type, each with its own alarm rule.
     */
    public const PROFILES = [
        'ac_temperature' => 'Suhu AC (inlet / outlet)',
        'sensors' => 'Sensor umum',
    ];

    /**
     * A new technical ID such as "dev-7f3a": broker username, topic segment
     * and lookup key. Lowercase letters, digits and a dash only, so it is safe
     * in MQTT topics and ACLs, and short enough for the firmware (max 40).
     * People see the free-text name instead.
     */
    public static function newIdentifier(): string
    {
        for ($length = 4; ; $length += 2) {
            for ($try = 0; $try < 10; $try++) {
                $id = 'dev-'.bin2hex(random_bytes($length / 2));
                if (! self::query()->whereRaw('lower(identifier) = ?', [$id])->exists()) {
                    return $id;
                }
            }
        }
    }

    /** Short description of what the device measures, for lists. */
    public function sensorSummary(): string
    {
        if ($this->isAcTemperature()) {
            return self::PROFILES['ac_temperature'];
        }
        $names = $this->channels->map(fn (DeviceChannel $c) => $c->sensorType?->name ?? $c->label)->unique()->values();

        return $names->isEmpty() ? self::PROFILES['sensors'] : $names->join(', ');
    }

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
            'adopted_at' => 'datetime',
            'release_pending' => 'boolean',
            'config_version' => 'integer',
            'applied_config_version' => 'integer',
            'reading_interval_ms' => 'integer',
            'onewire_pin' => 'integer',
            'hardware' => 'array',
            'hardware_at' => 'datetime',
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

    public function channels(): HasMany
    {
        return $this->hasMany(DeviceChannel::class)->with('sensorType')->orderBy('position')->orderBy('id');
    }

    public function isAdopted(): bool
    {
        return $this->adopted_at !== null;
    }

    public function isAcTemperature(): bool
    {
        return $this->profile === 'ac_temperature';
    }

    /** Channel key holding the given role (inlet/outlet); "in"/"out" when none is set. */
    public function roleKey(string $role): string
    {
        $channel = $this->channels->firstWhere('role', $role);

        return $channel?->key ?? ($role === 'inlet' ? 'in' : 'out');
    }

    /**
     * The sensor setup sent to the board (retained on <prefix>/<id>/config).
     * Channels that are not complete yet (probe not chosen) are left out.
     *
     * @return array<string, mixed>
     */
    public function sensorConfig(): array
    {
        return [
            'v' => $this->config_version,
            'interval_ms' => $this->reading_interval_ms,
            'onewire_pin' => $this->onewire_pin,
            'channels' => $this->channels->filter->isComplete()->map->toConfig()->values()->all(),
        ];
    }

    /** @return list<array{rom: string, t: ?float}> DS18B20 probes the board last reported */
    public function probes(): array
    {
        return $this->hardware['probes'] ?? [];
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

    /** Detection rule keys; each is stored in a rule_* column of the device. */
    public const RULE_KEYS = ['temp_high', 'delta_min', 'confirm_seconds', 'clear_seconds', 'online_timeout_seconds'];

    /** Values a new device starts with in the registration form. */
    public const STARTING_RULES = [
        'temp_high' => 30.0,
        'delta_min' => 3.0,
        'confirm_seconds' => 5,
        'clear_seconds' => 5,
        'online_timeout_seconds' => 120,
    ];

    /**
     * This device's own detection rules.
     *
     * @return array{temp_high: float, delta_min: float, confirm_seconds: int, clear_seconds: int, online_timeout_seconds: int}
     */
    public function rules(): array
    {
        $rules = [];
        foreach (self::RULE_KEYS as $key) {
            $value = $this->getAttribute("rule_{$key}") ?? self::STARTING_RULES[$key];
            $rules[$key] = in_array($key, ['temp_high', 'delta_min'], true) ? (float) $value : (int) $value;
        }

        return $rules;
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
