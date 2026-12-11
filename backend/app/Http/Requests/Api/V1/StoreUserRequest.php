<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\AssignsRole;
use App\Http\Requests\Api\V1\Concerns\PreventsPrivilegeEscalation;
use App\Models\User;
use App\Support\UserIdentity;
use Illuminate\Foundation\Http\FormRequest;

class StoreUserRequest extends FormRequest
{
    use AssignsRole, PreventsPrivilegeEscalation;

    /**
     * users.manage, and the actor holds every permission the new user's role would give: the role
     * named by role_id, else the built-in role of `role`.
     */
    public function authorize(): bool
    {
        if (! $this->user()->hasPermission('users.manage')) {
            return false;
        }

        if ($this->has('role_id')) {
            // An invisible or malformed role_id fails validation (422).
            if ($role = $this->requestedRole()) {
                $this->assertCoversRole($role);
            }
        } else {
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
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_string($value) && $this->emailIsTaken($value, null)) {
                        $fail('The email has already been taken.');
                    }
                },
            ],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9\s\-]{6,19}$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_string($value) && $this->phoneIsTaken($value, null)) {
                        $fail('The phone has already been taken.');
                    }
                },
            ],
            'password' => ['required', 'string', 'min:8'],
            ...$this->roleRules(creating: true),
            'location_id' => ['nullable', 'integer', 'exists:locations,id', $this->locationOfTypeRule()],
            'is_active' => ['nullable', 'boolean'],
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
