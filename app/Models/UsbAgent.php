<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

// A USB agent: the program on a PC that detects boards plugged into its COM
// ports (see draftkodeiot/usb-agent). Logs into the broker as `identifier`
// with a token whose sha256 is `token_hash`.
//
// The agent with identifier LOCAL_IDENTIFIER is the website's own: it runs on
// the PC that runs the website, started by `php artisan usb:watch`, which
// creates it and gives it a new token on every start. Nobody downloads a
// config for it.
class UsbAgent extends Model
{
    /** newIdentifier() makes agent-<6 chars>, so this one never collides. */
    public const LOCAL_IDENTIFIER = 'agent-local';

    public const LOCAL_NAME = 'Server ini';

    protected $fillable = ['identifier', 'name', 'token_hash', 'online', 'ports', 'agent_version', 'host', 'last_seen_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'online' => 'boolean',
            'ports' => 'array',
            'last_seen_at' => 'datetime',
        ];
    }

    public static function newIdentifier(): string
    {
        do {
            $id = 'agent-'.Str::lower(Str::random(6));
        } while (self::query()->where('identifier', $id)->exists());

        return $id;
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    public function isLocal(): bool
    {
        return $this->identifier === self::LOCAL_IDENTIFIER;
    }

    public function tokenMatches(string $token): bool
    {
        return hash_equals($this->token_hash, hash('sha256', $token));
    }

    /** @return list<array<string, mixed>> */
    public function portList(): array
    {
        return array_values(array_filter($this->ports ?? [], 'is_array'));
    }

    /** @return array<string, mixed>|null */
    public function port(string $name): ?array
    {
        foreach ($this->portList() as $port) {
            if (($port['port'] ?? null) === $name) {
                return $port;
            }
        }

        return null;
    }
}
