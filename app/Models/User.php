<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'tenant_id'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
// is_admin is sent with the signed-in user so the front end can show admin links.
#[Appends(['is_admin'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    /** Whether the user holds $role for exactly this scope: no club and no event means everywhere. */
    public function hasRole(int $role, ?int $clubId = null, ?int $eventId = null): bool
    {
        return UserRole::where('user_id', $this->id)
            ->where('role_id', $role)
            ->where('club_id', $clubId)
            ->where('event_id', $eventId)
            ->exists();
    }

    /** Site admins and global event admins run every event; a per-event admin runs only $eventId. */
    public function canManageEvents(?int $eventId = null): bool
    {
        return $this->is_admin
            || $this->hasRole(Role::EVENT_ADMIN)
            || ($eventId !== null && $this->hasRole(Role::EVENT_ADMIN, eventId: $eventId));
    }

    protected function isAdmin(): Attribute
    {
        return Attribute::get(fn () => $this->hasRole(Role::SITE_ADMIN))->shouldCache();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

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
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
