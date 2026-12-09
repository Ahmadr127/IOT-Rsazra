<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_OPERATOR = 'operator';

    public const ROLE_VIEWER = 'viewer';

    public const ROLES = [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER];

    private const PERMISSIONS = [
        'users.manage' => [self::ROLE_ADMIN],
        'devices.view' => [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER],
        'devices.manage' => [self::ROLE_ADMIN, self::ROLE_OPERATOR],
        // "Atur grafik": everybody sees a device's chart settings, only admins change them.
        'charts.manage' => [self::ROLE_ADMIN],
        'telemetry.view' => [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER],
        'commands.view' => [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER],
        'commands.create' => [self::ROLE_ADMIN, self::ROLE_OPERATOR],
    ];

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** @param string|list<string> $roles */
    public function hasRole(string|array $roles): bool
    {
        return in_array($this->role, (array) $roles, true);
    }

    public function hasPermission(string $permission): bool
    {
        return isset(self::PERMISSIONS[$permission])
            && $this->hasRole(self::PERMISSIONS[$permission]);
    }
}
