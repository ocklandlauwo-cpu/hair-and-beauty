<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\PreventsPrivilegeEscalation;
use App\Models\User;
use App\Support\UserIdentity;
use Illuminate\Foundation\Http\FormRequest;

class UpdateUserRequest extends FormRequest
{
    use PreventsPrivilegeEscalation;

    /**
     * users.manage; any change (profile, password, active flag, role) needs every permission the
     * user holds now, and a role change every permission of the new role.
     */
    public function authorize(): bool
    {
        if (! $this->user()->hasPermission('users.manage')) {
            return false;
        }

        $target = $this->route('user');
        if ($target instanceof User) {
            $this->assertCoversUser($target);
        }
        // Only a real role change: resending the user's current role is not an escalation.
        if ($this->has('role') && (! $target instanceof User || $this->input('role') !== $target->role)) {
            $this->assertCoversBase($this->input('role'));
        }

        return true;
    }

    /** Emails are canonical (trimmed, lowercase), like the User model stores them. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => User::canonicalEmail($this->input('email'))]);
        }
    }

    public function rules(): array
    {
        $userId = $this->route('user')?->id;

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_string($value) && $this->emailIsTaken($value, $this->route('user')?->id)) {
                        $fail('The email has already been taken.');
                    }
                },
            ],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9\s\-]{6,19}$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_string($value) && $this->phoneIsTaken($value, $this->route('user')?->id)) {
                        $fail('The phone has already been taken.');
                    }
                },
            ],
            'password' => ['sometimes', 'string', 'min:8'],
            'role' => ['sometimes', 'in:admin,store_keeper,seller'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** Global, case-insensitive email uniqueness (see UserIdentity). */
    protected function emailIsTaken(string $email, ?int $ignoreId): bool
    {
        return UserIdentity::emailIsTaken($email, $ignoreId);
    }

    /** Global phone uniqueness in canonical form (see UserIdentity). */
    protected function phoneIsTaken(string $phone, ?int $ignoreId): bool
    {
        return UserIdentity::phoneIsTaken($phone, $ignoreId);
    }
}
