<?php

namespace App\Models;

use App\Services\ListenerHealth;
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
        'rule_confirm_seconds',
        'rule_clear_seconds',
        'rule_online_timeout_seconds',
        'reading_interval_ms',
        'onewire_pin',
    ];

    protected $hidden = [
        'api_token_hash',
        'adoption_claim',
        'sims_password',
    ];

    /** Same as the column defaults, so a new model knows them before it is reloaded. */
    protected $attributes = [
        'config_version' => 0,
        'reading_interval_ms' => 2000,
        'onewire_pin' => 4,
        'release_pending' => false,
        'sims_enabled' => false,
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
        $names = $this->channels->map(fn (DeviceChannel $c) => $c->sensorType?->name ?? $c->label)->unique()->values();

        return $names->isEmpty() ? 'Belum ada sensor' : $names->join(', ');
    }

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'last_seen_at' => 'datetime',
            'live_at' => 'datetime',
            'abnormal_since' => 'datetime',
            'normal_since' => 'datetime',
            'fault_since' => 'datetime',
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
            'wifi_rssi' => 'integer',
            'booted_at' => 'datetime',
            'outage_started_at' => 'datetime',
            'outage_ended_at' => 'datetime',
            'chart_settings' => 'array',
            'probation_started_at' => 'datetime',
            'probation_until' => 'datetime',
            'sims_enabled' => 'boolean',
            'sims_titik_pantau_id' => 'integer',
            'sims_lokasi_id' => 'integer',
            'sims_board' => 'array',
            'sims_board_at' => 'datetime',
            'sims_last_success_at' => 'datetime',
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

    /**
     * Line colours an admin can pick in "Atur grafik" (hex => name). Saving
     * accepts only these; colours saved before this list existed still draw.
     */
    public const CHART_PALETTE = [
        '#007774' => 'Teal',
        '#dc2626' => 'Merah',
        '#16a34a' => 'Hijau',
        '#2563eb' => 'Biru',
        '#eab308' => 'Kuning',
        '#ea580c' => 'Oranye',
        '#7c3aed' => 'Ungu',
        '#6b7280' => 'Abu-abu',
        '#1f2937' => 'Hitam',
    ];

    /** Default line colours, in the order of the charted sensors (all from CHART_PALETTE). */
    public const CHART_COLORS = ['#007774', '#6b7280', '#2563eb', '#ea580c'];

    /** The palette colour closest to $hex (RGB distance), for colours saved before the palette. */
    public static function nearestChartColor(string $hex): string
    {
        $hex = strtolower($hex);
        if (isset(self::CHART_PALETTE[$hex])) {
            return $hex;
        }
        if (! preg_match('/\A#[0-9a-f]{6}\z/', $hex)) {
            return self::CHART_COLORS[0];
        }
        $rgb = fn (string $h) => array_map('hexdec', str_split(substr($h, 1), 2));
        [$r, $g, $b] = $rgb($hex);
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach (array_keys(self::CHART_PALETTE) as $candidate) {
            [$cr, $cg, $cb] = $rgb($candidate);
            $distance = ($r - $cr) ** 2 + ($g - $cg) ** 2 + ($b - $cb) ** 2;
            if ($distance < $bestDistance) {
                [$best, $bestDistance] = [$candidate, $distance];
            }
        }

        return $best;
    }

    /** "Atur grafik" defaults; a device without saved settings uses these. */
    public const CHART_DEFAULTS = [
        'y_mode' => 'auto',      // auto | fixed
        'y_min' => null,
        'y_max' => null,
        'show_limits' => true,   // dashed line at each sensor's ALARM limit
        'hidden' => [],          // sensor keys left out (new sensors show)
        'colors' => [],          // sensor key => #rrggbb, only the changed ones
    ];

    /** Sensors with numbers (on/off inputs are not charted), in display order. */
    public function chartedChannels()
    {
        return $this->channels->reject->isDigital()->values();
    }

    /**
     * Chart settings in effect: saved values over the defaults, limited to
     * sensors the device still has. 'colors' holds every charted sensor.
     *
     * @return array{y_mode: string, y_min: ?float, y_max: ?float, show_limits: bool, hidden: list<string>, colors: array<string, string>}
     */
    public function chartSettings(): array
    {
        $saved = is_array($this->chart_settings) ? $this->chart_settings : [];
        $s = array_merge(self::CHART_DEFAULTS, array_intersect_key($saved, self::CHART_DEFAULTS));
        $charted = $this->chartedChannels();
        $keys = $charted->pluck('key')->all();

        $fixed = $s['y_mode'] === 'fixed' && is_numeric($s['y_min']) && is_numeric($s['y_max']) && (float) $s['y_min'] < (float) $s['y_max'];
        $s['y_mode'] = $fixed ? 'fixed' : 'auto';
        $s['y_min'] = $fixed ? (float) $s['y_min'] : null;
        $s['y_max'] = $fixed ? (float) $s['y_max'] : null;
        $s['show_limits'] = (bool) $s['show_limits'];
        $s['hidden'] = array_values(array_intersect(is_array($s['hidden']) ? $s['hidden'] : [], $keys));
        $saved = is_array($s['colors']) ? $s['colors'] : [];
        $s['colors'] = [];
        foreach ($charted as $i => $channel) {
            $color = $saved[$channel->key] ?? null;
            $s['colors'][$channel->key] = is_string($color) && preg_match('/\A#[0-9a-f]{6}\z/i', $color)
                ? strtolower($color)
                : self::CHART_COLORS[$i % count(self::CHART_COLORS)];
        }

        return $s;
    }

    /**
     * "Atur tampilan kartu" defaults: the look of one sensor card (gauge or
     * small chart) on the Dashboard and the device page. Saved per sensor key
     * under chart_settings['cards'], next to (and apart from) the Riwayat
     * settings above; only cards that differ from these are stored.
     */
    public const CARD_DEFAULTS = [
        'y_mode' => 'auto',      // auto (from the ALARM limits) | fixed
        'y_min' => null,
        'y_max' => null,
        'show_limits' => true,   // dashed ALARM lines on a small chart
    ];

    /** Saved card looks, sensor key => raw settings. */
    public function savedCardSettings(): array
    {
        $cards = is_array($this->chart_settings) ? ($this->chart_settings['cards'] ?? []) : [];

        return is_array($cards) ? $cards : [];
    }

    /**
     * Card look in effect for one sensor: saved values over the defaults.
     *
     * @return array{y_mode: string, y_min: ?float, y_max: ?float, show_limits: bool}
     */
    public function cardSettings(string $key): array
    {
        $saved = $this->savedCardSettings()[$key] ?? [];
        $s = array_merge(self::CARD_DEFAULTS, is_array($saved) ? array_intersect_key($saved, self::CARD_DEFAULTS) : []);
        $fixed = $s['y_mode'] === 'fixed' && is_numeric($s['y_min']) && is_numeric($s['y_max']) && (float) $s['y_min'] < (float) $s['y_max'];

        return [
            'y_mode' => $fixed ? 'fixed' : 'auto',
            'y_min' => $fixed ? (float) $s['y_min'] : null,
            'y_max' => $fixed ? (float) $s['y_max'] : null,
            'show_limits' => (bool) $s['show_limits'],
        ];
    }

    /** chart_settings with the card looks replaced (null when nothing is left). */
    public function chartSettingsWithCards(array $cards): ?array
    {
        $all = is_array($this->chart_settings) ? $this->chart_settings : [];
        unset($all['cards']);
        if ($cards !== []) {
            $all['cards'] = $cards;
        }

        return $all === [] ? null : $all;
    }

    /** What the "Atur grafik" dialog needs to open for this device. */
    public function chartSettingsPayload(): array
    {
        return [
            'device' => $this->identifier,
            'name' => $this->name,
            'url' => route('devices.chart-settings.update', $this),
            'sensors' => $this->chartedChannels()->map(fn ($c) => ['key' => $c->key, 'label' => $c->label])->all(),
            'palette' => collect(self::CHART_PALETTE)->map(fn ($name, $hex) => ['hex' => $hex, 'name' => $name])->values()->all(),
            'settings' => $settings = $this->chartSettings(),
            // What the dialog preselects: a colour saved before the palette
            // existed shows as the nearest palette colour.
            'choices' => array_map(self::nearestChartColor(...), $settings['colors']),
        ];
    }

    public function channels(): HasMany
    {
        return $this->hasMany(DeviceChannel::class)->with('sensorType')->orderBy('position')->orderBy('id');
    }

    public function isAdopted(): bool
    {
        return $this->adopted_at !== null;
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
     * @return array{state: string, at: \Illuminate\Support\Carbon}|null
     */
    public function currentCondition(): ?array
    {
        $event = $this->latestEvent;

        if ($this->live_at && (! $event || $this->live_at->gte($event->received_at))) {
            return [
                'state' => $this->live_state,
                'at' => $this->live_at,
            ];
        }

        return $event
            ? $event->only(['state']) + ['at' => $event->received_at]
            : null;
    }

    /** Detection rule keys; each is stored in a rule_* column of the device. */
    public const RULE_KEYS = ['confirm_seconds', 'clear_seconds', 'online_timeout_seconds'];

    /** Values a new device starts with in the registration form. */
    public const STARTING_RULES = [
        'confirm_seconds' => 5,
        'clear_seconds' => 5,
        'online_timeout_seconds' => 120,
    ];

    /**
     * This device's own detection rules.
     *
     * @return array{confirm_seconds: int, clear_seconds: int, online_timeout_seconds: int}
     */
    public function rules(): array
    {
        $rules = [];
        foreach (self::RULE_KEYS as $key) {
            $value = $this->getAttribute("rule_{$key}") ?? self::STARTING_RULES[$key];
            $rules[$key] = (int) $value;
        }

        return $rules;
    }

    /** Newly registered and no valid sensor value yet (see App\Services\RegistrationProbation). */
    public function onProbation(): bool
    {
        return $this->probation_started_at !== null;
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

    /** Below this the Wi-Fi signal is shown as weak. */
    public const WEAK_RSSI = -75;

    /** Why the last outage happened, as people read it. */
    public const OUTAGE_CAUSES = [
        'network' => 'Koneksi WiFi/jaringan (papan tetap menyala)',
        'power' => 'Listrik mati (papan menyala ulang)',
        'brownout' => 'Daya drop (tegangan listrik turun)',
        'crash' => 'Papan error lalu restart sendiri',
        'restart' => 'Papan restart (perintah atau pembaruan)',
        'reset_button' => 'Tombol reset di papan ditekan',
        'server' => 'Server/broker mati (bukan perangkat)',
        'unknown' => 'Tidak diketahui (firmware lama, belum melapor)',
        'pending' => 'Menunggu laporan papan...',
    ];

    /** Board start reasons (firmware 2.3.0 "boot") to an outage cause. */
    public const BOOT_CAUSES = [
        'power_on' => 'power',
        'brownout' => 'brownout',
        'panic' => 'crash',
        'watchdog' => 'crash',
        'software' => 'restart',
        'external' => 'reset_button',
    ];

    public const BOOT_REASONS = [
        'power_on' => 'Listrik nyala',
        'brownout' => 'Daya drop',
        'panic' => 'Error program',
        'watchdog' => 'Papan macet (watchdog)',
        'software' => 'Restart oleh perintah',
        'external' => 'Tombol reset',
        'other' => 'Lainnya',
    ];

    /** ONLINE, OFFLINE, NONAKTIF, or UNKNOWN while the server itself is not receiving. */
    public function connectionState(): string
    {
        if (! $this->is_enabled) {
            return 'disabled';
        }
        if ($this->isOnline()) {
            return 'online';
        }

        return ListenerHealth::isDown() ? 'unknown' : 'offline';
    }

    public function signalLabel(): ?string
    {
        if ($this->wifi_rssi === null) {
            return null;
        }

        return match (true) {
            $this->wifi_rssi >= -60 => 'kuat',
            $this->wifi_rssi >= self::WEAK_RSSI => 'sedang',
            default => 'lemah',
        };
    }

    public function lastOutageLabel(): ?string
    {
        return $this->outage_cause ? (self::OUTAGE_CAUSES[$this->outage_cause] ?? $this->outage_cause) : null;
    }

    /**
     * Best guess while the device is offline right now; the real cause is
     * only known once the board is back and reports how it started.
     *
     * @return array{cause: string, text: string}|null null while online
     */
    public function offlineHint(): ?array
    {
        $state = $this->connectionState();
        if ($state === 'unknown') {
            return ['cause' => 'server', 'text' => 'Server penerima data mati; status perangkat belum bisa diketahui.'];
        }
        if ($state !== 'offline' || $this->last_seen_at === null) {
            return null;
        }

        // Devices on the same Wi-Fi that went quiet within a minute of this one.
        $others = self::query()
            ->whereKeyNot($this->getKey())
            ->where('is_enabled', true)
            ->when($this->wifi_ssid !== null, fn ($q) => $q->where('wifi_ssid', $this->wifi_ssid))
            ->whereBetween('last_seen_at', [$this->last_seen_at->copy()->subMinute(), $this->last_seen_at->copy()->addMinute()])
            ->get()
            ->reject->isOnline()
            ->count();
        if ($others > 0) {
            return ['cause' => 'network', 'text' => "Kemungkinan jaringan: {$others} perangkat lain di WiFi yang sama putus bersamaan."];
        }
        if ($this->wifi_rssi !== null && $this->wifi_rssi < self::WEAK_RSSI) {
            return ['cause' => 'weak_signal', 'text' => "Belum pasti. Sinyal WiFi terakhir lemah ({$this->wifi_rssi} dBm), kemungkinan jaringan."];
        }

        return ['cause' => 'waiting', 'text' => 'Belum diketahui. Penyebab (listrik atau jaringan) muncul setelah papan tersambung lagi.'];
    }

    /**
     * The entry a physical board belongs to. A chip's MAC never changes, so it
     * also tells a board whose login was wiped by flashing. $identifier is the
     * login the board says it holds: it only counts while no board's MAC is
     * known for that entry, or it could take the entry of the board that
     * replaced it.
     */
    public static function forBoard(?string $mac, ?string $identifier = null): ?self
    {
        $device = $mac ? self::query()->where('mac_address', strtoupper($mac))->first() : null;

        return $device ?? ($identifier
            ? self::query()->where('identifier', $identifier)->whereNull('mac_address')->first()
            : null);
    }
}
