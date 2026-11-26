<?php

namespace App\Models;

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
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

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
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'location_id' => 'integer',
            'business_id' => 'integer',
        ];
    }

    /**
     * business_id is deliberately not fillable: it comes from the DB default (the session's
     * business context) or from trusted code, never from request input.
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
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
