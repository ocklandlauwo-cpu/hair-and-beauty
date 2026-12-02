<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use App\Support\UserIdentity;
use Illuminate\Foundation\Http\FormRequest;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('users.manage');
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
