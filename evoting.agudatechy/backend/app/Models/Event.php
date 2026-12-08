<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Event extends Model
{
    // Deleted events sit in a bin for 30 days (platform admin can restore), then are purged.
    use HasFactory, SoftDeletes;

    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';

    public const RESULTS_LIVE = 'live';
    public const RESULTS_AFTER_CLOSE = 'after_close';
    public const RESULTS_PRIVATE = 'private';
    public const RESULTS_OPTIONS = [self::RESULTS_LIVE, self::RESULTS_AFTER_CLOSE, self::RESULTS_PRIVATE];

    /** standard = a normal election; floor = a floor election (posts voted on one at a time at the meeting). */
    public const MODE_STANDARD = 'standard';
    public const MODE_FLOOR = 'floor';

    protected $fillable = [
        'user_id',
        'name',
        'description',
        'link_token',
        'mode',
        'starts_at',
        'ends_at',
        'results_visibility',
        'reminder_at',
        'nominations_enabled',
        'nominations_ends_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'reminder_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'nominations_enabled' => 'boolean',
        'floor_live_counts' => 'boolean',
        'nominations_ends_at' => 'datetime',
    ];

    protected $attributes = [
        'results_visibility' => self::RESULTS_AFTER_CLOSE,
        'mode' => self::MODE_STANDARD,
    ];

    protected $appends = ['status', 'ballot_locked', 'brand_logo_url'];

    protected $hidden = ['brand_logo_path'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** In the order they were added, which is the order on the ballot. */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class)->orderBy('id');
    }

    /** In the order they were added, which is the order on the ballot. */
    public function candidates(): HasMany
    {
        return $this->hasMany(Candidate::class)->orderBy('id');
    }

    /** Floor elections only: the posts voted on at the meeting, in order. */
    public function rounds(): HasMany
    {
        return $this->hasMany(FloorRound::class)->orderBy('position')->orderBy('id');
    }

    public function isFloor(): bool
    {
        return $this->mode === self::MODE_FLOOR;
    }

    /** Normal-election endpoints (ballot, candidates, nominations, certificates, reset) refuse a floor election. */
    public function ensureStandard(): void
    {
        if ($this->isFloor()) {
            abort(response()->json(['message' => 'This isn’t available for a floor election.'], 409));
        }
    }

    public function voters(): HasMany
    {
        return $this->hasMany(Voter::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(EventMember::class);
    }

    public function nominations(): HasMany
    {
        return $this->hasMany(Nomination::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(ResultCertificate::class);
    }

    /** Nominations are being accepted right now (and voting hasn't started). */
    public function nominationsOpen(): bool
    {
        return $this->nominations_enabled
            && (! $this->nominations_ends_at || $this->nominations_ends_at->isFuture())
            && ! $this->hasVotes()
            && $this->status !== self::STATUS_COMPLETED;
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    protected function status(): Attribute
    {
        return Attribute::get(function () {
            $now = now();
            if ($this->starts_at && $now->lt($this->starts_at)) {
                return self::STATUS_UPCOMING;
            }
            if ($this->ends_at && $now->gt($this->ends_at)) {
                return self::STATUS_COMPLETED;
            }
            return self::STATUS_ACTIVE;
        });
    }

    protected function brandLogoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->brand_logo_path ? asset($this->brand_logo_path) : null);
    }

    /**
     * Once the first vote is in (or voting has closed) the ballot structure is
     * frozen: no adding/removing/moving categories or candidates, no change of
     * pick limits. Cosmetic fixes (names, photos) stay possible
     * and are audited.
     */
    protected function ballotLocked(): Attribute
    {
        return Attribute::get(fn () => $this->status === self::STATUS_COMPLETED || $this->hasVotes());
    }

    public function hasVotes(): bool
    {
        if (array_key_exists('voted_count', $this->attributes)) {
            return (int) $this->attributes['voted_count'] > 0;
        }
        return $this->voters()->whereNotNull('used_at')->exists();
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** Whether the public results page may show the tally right now. */
    public function resultsArePublic(): bool
    {
        return match ($this->results_visibility) {
            self::RESULTS_LIVE => true,
            self::RESULTS_AFTER_CLOSE => $this->status === self::STATUS_COMPLETED,
            default => false,
        };
    }

    /**
     * Public lookup by voting-link token. Events of suspended organisers are
     * treated as not found, so their ballots and results go dark at once.
     * Only events of the given mode: the normal voting pages never find a floor
     * election, and the floor pages never find a normal one.
     */
    public function scopePublicToken(Builder $query, string $token, string $mode = self::MODE_STANDARD): Builder
    {
        return $query->where('link_token', $token)
            ->where('mode', $mode)
            ->whereHas('user', fn (Builder $q) => $q->whereNull('suspended_at'));
    }

    /** Members' voting page: /vote/{token}, or /floor/{token} for a floor election. */
    public function votingUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . ($this->isFloor() ? '/floor/' : '/vote/') . $this->link_token;
    }

    /** Events this user owns or co-organises. */
    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('user_id', $user->id)
            ->orWhereHas('members', fn (Builder $m) => $m->where('user_id', $user->id)));
    }

    /** Filter by computed status (upcoming / active / completed) in SQL. */
    public function scopeWithStatus(Builder $query, string $status): Builder
    {
        $now = now();
        return match ($status) {
            self::STATUS_UPCOMING => $query->whereNotNull('starts_at')->where('starts_at', '>', $now),
            self::STATUS_COMPLETED => $query->whereNotNull('ends_at')->where('ends_at', '<', $now),
            self::STATUS_ACTIVE => $query
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now)),
            default => $query,
        };
    }

    /** Not closed yet (open now, or opening later). */
    public function scopeNotClosed(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }
}
