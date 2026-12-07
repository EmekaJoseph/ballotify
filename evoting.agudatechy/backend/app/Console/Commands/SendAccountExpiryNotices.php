<?php

namespace App\Console\Commands;

use App\Mail\AccountValidityNotice;
use App\Models\User;
use App\Support\AccountLogger;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;

/**
 * Emails organisers whose validity period ends within 3 days, and those whose period
 * has just ended. Each email goes once per period (renewing starts them afresh).
 * Runs every ten minutes from the scheduler. The dashboard lock itself needs no job.
 */
class SendAccountExpiryNotices extends Command
{
    protected $signature = 'ballotify:account-expiry';

    protected $description = 'Email organisers whose account validity is ending or has ended';

    public function handle(): int
    {
        $soon = $this->accounts()->whereNull('expiry_warned_at')
            ->where('access_expires_at', '>', now())
            ->where('access_expires_at', '<=', now()->addDays(3))
            ->get();
        foreach ($soon as $user) {
            if ($this->claim($user, 'expiry_warned_at')) {
                $this->send($user, 'soon');
            }
        }

        $ended = $this->accounts()->whereNull('expiry_notified_at')
            ->where('access_expires_at', '<=', now())
            ->get();
        foreach ($ended as $user) {
            if ($this->claim($user, 'expiry_notified_at')) {
                AccountLogger::record('account.expired', 'Validity period ended: dashboard locked until renewed', $user, null);
                $this->send($user, 'expired');
            }
        }

        $this->info("Expiry emails: {$soon->count()} ending soon, {$ended->count()} expired.");

        return self::SUCCESS;
    }

    /** Approved organiser accounts with a validity period (never admins, never suspended ones). */
    private function accounts(): Builder
    {
        return User::query()->where('is_admin', false)->whereNull('suspended_at')
            ->whereNotNull('approved_at')->whereNotNull('access_expires_at');
    }

    /** Mark it first, so two overlapping runs can't email twice. */
    private function claim(User $user, string $column): bool
    {
        return User::whereKey($user->id)->whereNull($column)->update([$column => now()]) > 0;
    }

    private function send(User $user, string $kind): void
    {
        try {
            Mail::to($user->email)->send(new AccountValidityNotice($user, $kind));
        } catch (\Throwable $e) {
            report($e); // one bad address or a mail outage must not stop the others
        }
    }
}
