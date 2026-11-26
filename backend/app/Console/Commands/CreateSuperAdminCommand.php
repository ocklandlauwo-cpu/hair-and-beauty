<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CreateSuperAdminCommand extends Command
{
    protected $signature = 'platform:create-super-admin {email} {name}';

    protected $description = 'Create a platform super administrator (not tied to any business)';

    public function handle(): int
    {
        // Stored lowercase (User mutator); login and the unique index ignore case.
        $email = User::canonicalEmail($this->argument('email'));

        if (User::withoutGlobalScopes()->whereRaw('lower(email) = ?', [$email])->exists()) {
            $this->error("A user with email {$email} already exists.");

            return self::FAILURE;
        }

        $password = $this->secret('Password');
        $confirm = $this->secret('Confirm password');

        if ($password !== $confirm) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }
        if (strlen((string) $password) < 8) {
            $this->error('Password must be at least 8 characters.');

            return self::FAILURE;
        }

        $user = new User(['name' => $this->argument('name'), 'email' => $email, 'password' => $password]);
        $user->role = 'super_admin';
        $user->business_id = null; // explicit NULL so the DB session default cannot assign a business
        $user->save();

        if ($user->fresh()?->business_id !== null) {
            $user->delete();
            $this->error('Super admin unexpectedly got a business; aborted.');

            return self::FAILURE;
        }

        $this->info("Super admin {$email} created.");

        return self::SUCCESS;
    }
}
