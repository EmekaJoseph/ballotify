<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\AccountLogger;
use Illuminate\Console\Command;

/**
 * Last resort when someone has lost both their authenticator phone and their recovery
 * codes: turn two-step login off from the server, so they can sign in with the password
 * and set it up again. Needs server access, so it can't be done from the web.
 */
class TwoFactorOff extends Command
{
    protected $signature = 'ballotify:two-factor-off {email : The account\'s email address}';

    protected $description = 'Turn off two-step login for an account (lost phone and recovery codes)';

    public function handle(): int
    {
        $user = User::where('email', strtolower(trim($this->argument('email'))))->first();
        if (! $user) {
            $this->error('No account with that email.');
            return self::FAILURE;
        }
        if (! $user->two_factor_enabled) {
            $this->info('Two-step login is already off for this account.');
            return self::SUCCESS;
        }
        if (! $this->confirm("Turn off two-step login for {$user->email}?", true)) {
            return self::FAILURE;
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
        $user->tokens()->delete(); // sign out everywhere; they sign in again with the password
        AccountLogger::record('account.2fa', 'Two-step login turned off from the server (lost phone)', $user, null);

        $this->info('Done. They can sign in with their password, then turn two-step login on again in Profile.');

        return self::SUCCESS;
    }
}
