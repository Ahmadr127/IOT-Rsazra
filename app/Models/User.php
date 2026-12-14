<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class User extends Authenticatable
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_OPERATOR = 'operator';

    public const ROLE_VIEWER = 'viewer';

    public const ROLES = [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER];

    public const LAST_ADMIN_MESSAGE = 'Minimal harus ada satu akun admin.';

    public const DISABLED_MESSAGE = 'Akun dinonaktifkan. Hubungi admin.';

    private const PERMISSIONS = [
        'users.manage' => [self::ROLE_ADMIN],
        'devices.view' => [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER],
        'devices.manage' => [self::ROLE_ADMIN, self::ROLE_OPERATOR],
        // "Atur grafik": everybody sees a device's chart settings, only admins change them.
        'charts.manage' => [self::ROLE_ADMIN],
        'telemetry.view' => [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER],
        'commands.view' => [self::ROLE_ADMIN, self::ROLE_OPERATOR, self::ROLE_VIEWER],
        'commands.create' => [self::ROLE_ADMIN, self::ROLE_OPERATOR],
        // "Sudah ditangani" on the ALARM banner; viewers only see the banner.
        'alarms.acknowledge' => [self::ROLE_ADMIN, self::ROLE_OPERATOR],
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
        'full_name',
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
            'must_change_password' => 'boolean',
            'disabled_at' => 'datetime',
        ];
    }

    /** Name shown in the UI: "Nama lengkap", or the username when none is set. */
    public function getDisplayNameAttribute(): string
    {
        $fullName = trim((string) $this->full_name);

        return $fullName !== '' ? $fullName : (string) $this->username;
    }

    public function isActive(): bool
    {
        return $this->disabled_at === null;
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('disabled_at');
    }

    /**
     * Ends the user's logins elsewhere: rotates the "remember me" token and,
     * with the database session driver, deletes their session rows.
     * $keepSessionId (the caller's own session) is left alone.
     */
    public function endSessions(?string $keepSessionId = null): void
    {
        $this->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $this->getKey())
            ->when($keepSessionId, fn ($query) => $query->where('id', '<>', $keepSessionId))
            ->delete();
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

    /**
     * Refuses to let the last active admin account lose its admin role, be
     * disabled or be deleted. A disabled admin does not count: it cannot log in.
     * Call inside a DB transaction: the admin rows stay locked until it ends.
     *
     * @throws ValidationException with LAST_ADMIN_MESSAGE on $field in $errorBag
     */
    public static function ensureNotLastAdmin(self $user, string $field, string $errorBag = 'default'): void
    {
        if ($user->role !== self::ROLE_ADMIN || ! $user->isActive()) {
            return;
        }

        $admins = self::query()
            ->where('role', self::ROLE_ADMIN)
            ->active()
            ->lockForUpdate()
            ->get(['id']);

        if ($admins->count() <= 1) {
            throw ValidationException::withMessages([
                $field => __(self::LAST_ADMIN_MESSAGE),
            ])->errorBag($errorBag);
        }
    }
}
