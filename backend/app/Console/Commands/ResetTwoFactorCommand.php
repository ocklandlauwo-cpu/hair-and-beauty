<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\TwoFactor;
use Illuminate\Console\Command;

/** For a user who lost both their phone and their recovery codes: turns two-step login off. */
class ResetTwoFactorCommand extends Command
{
    protected $signature = 'auth:reset-two-factor {email : The user\'s email}';

    protected $description = 'Turn two-step login off for one user (lost phone and recovery codes)';

    public function handle(): int
    {
        $user = User::withoutGlobalScopes()->whereRaw('lower(email) = ?', [mb_strtolower(trim((string) $this->argument('email')))])->first();
        if ($user === null) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }
        TwoFactor::disable($user);
        $this->info("Two-step login is off for {$user->name} ({$user->email}). They sign in with their password and can turn it on again.");

        return self::SUCCESS;
    }
}
