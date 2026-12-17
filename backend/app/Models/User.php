<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use App\Support\Permissions;
use App\Support\PhoneNumber;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToBusiness, HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'location_id',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_last_step',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'location_id' => 'integer',
            'business_id' => 'integer',
            'role_id' => 'integer',
            // Two-step login: the secret and the recovery-code hashes are encrypted at rest.
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
        ];
    }

    /** The business's own role (role_id). The `role` attribute is the base role string RLS reads. */
    public function customRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /**
     * Whether this business user holds the permission key (see App\Support\Permissions). Not
     * Laravel's can(). Business-side checks are for business users: a user without a business
     * (the super admin outside an impersonation) holds none here, as the role checks refused them,
     * although Permissions::for() lists every key for them (/auth/me).
     */
    public function hasPermission(string $key): bool
    {
        return Permissions::has($this, $key) && $this->business_id !== null;
    }

    /** business_id is deliberately not fillable: it comes from the DB default or trusted code. */
    public function shouldAssignBusiness(): bool
    {
        return ! $this->isSuperAdmin();
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * Login matches emails ignoring case, and lower(email) is unique, so store them
     * canonical: trimmed and lowercase.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => $value === null ? null : self::canonicalEmail($value),
        );
    }

    public static function canonicalEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Store phones in canonical form so the unique index treats every format of a
     * number as the same. Blank becomes NULL (many users have no phone).
     */
    protected function phone(): Attribute
    {
        return Attribute::make(
            set: function (?string $value) {
                $normalized = $value === null ? '' : PhoneNumber::normalize($value);

                return $normalized === '' ? null : $normalized;
            },
        );
    }
}
