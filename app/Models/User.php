<?php

namespace App\Models;

use App\Enums\StaffRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A staff member who can log in to the POS.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'staff_code',
        'branch_id',
        'name',
        'email',
        'role',
        'phone',
        'password',
        'pin',
        'is_active',
        'joined_on',
    ];

    /**
     * Never sent in API responses.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'pin',
        'remember_token',
        'failed_pin_attempts',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'pin' => 'hashed',
            'role' => StaffRole::class,
            'is_active' => 'boolean',
            'joined_on' => 'date:Y-m-d',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** True while the account is locked after too many wrong PINs. */
    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /**
     * Permission ids this staff member has. The owner always has all of them.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        if ($this->role === StaffRole::Owner) {
            return array_keys(config('pos.permissions'));
        }

        return RolePermission::where('role', $this->role->value)->pluck('permission')->values()->all();
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /** Two-letter initials for the avatar, for example "PN" for Priya Nair. */
    public function initials(): string
    {
        $initials = collect(preg_split('/\s+/', trim($this->name)))
            ->map(fn (string $part) => mb_substr($part, 0, 1))
            ->take(2)
            ->implode('');

        return mb_strtoupper($initials);
    }
}
