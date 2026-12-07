<?php

namespace App\Models;

use App\Notifications\ResetPasswordLink;
use App\Notifications\VerifyEmailAddress;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'expiry_warned_at',
        'expiry_notified_at',
    ];

    /** awaiting_approval: a new account the platform admin hasn't approved yet (can't create events). */
    /** access_expired / access_days_left: the validity period the admin gave (see extendAccess). */
    protected $appends = ['two_factor_enabled', 'awaiting_approval', 'access_expired', 'access_days_left'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            // Encrypted at rest with APP_KEY.
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'is_admin' => 'boolean',
            'suspended_at' => 'datetime',
            'approved_at' => 'datetime',
            'access_expires_at' => 'datetime',
            'expiry_warned_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
            'onboarded_at' => 'datetime',
        ];
    }

    /** Co-organiser memberships (events shared with this user). */
    public function memberships(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EventMember::class);
    }

    public function events(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function getTwoFactorEnabledAttribute(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordLink($token));
    }

    /** Verification link points at the frontend, which confirms it with the API. */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailAddress());
    }

    /** The validity period has run out: the dashboard is locked until the admin renews it. Admins never expire. */
    public function isAccessExpired(): bool
    {
        return ! $this->is_admin && $this->access_expires_at !== null && $this->access_expires_at->lte(now());
    }

    public function getAccessExpiredAttribute(): bool
    {
        return $this->isAccessExpired();
    }

    /** Whole days left, counting a part-day as a day (0 = expired, null = no limit). */
    public function getAccessDaysLeftAttribute(): ?int
    {
        if ($this->is_admin || $this->access_expires_at === null) {
            return null;
        }
        $seconds = now()->diffInSeconds($this->access_expires_at, false);

        return $seconds <= 0 ? 0 : (int) ceil($seconds / 86400);
    }

    /**
     * Add days to the validity period: on top of the days still left (5 left + 14 = 19),
     * or from now if it has already run out. Starts the expiry emails afresh.
     */
    public function extendAccess(int $days): void
    {
        $from = $this->access_expires_at !== null && $this->access_expires_at->isFuture()
            ? $this->access_expires_at->copy()
            : now();

        $this->forceFill([
            'access_expires_at' => $from->addDays($days),
            'expiry_warned_at' => null,
            'expiry_notified_at' => null,
        ])->save();
    }

    /** New accounts wait for the platform admin; the admin itself never does. */
    public function getAwaitingApprovalAttribute(): bool
    {
        return ! $this->is_admin && $this->approved_at === null;
    }
}
