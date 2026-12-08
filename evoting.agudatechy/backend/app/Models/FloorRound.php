<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One post voted on at a floor election (see the floor election migration). */
class FloorRound extends Model
{
    public const DRAFT = 'draft';
    public const VOTING = 'voting';
    public const CLOSED = 'closed';
    public const DECLARED = 'declared';

    /** Nominees per round. */
    public const MIN_NOMINEES = 2;
    public const MAX_NOMINEES = 3;

    protected $fillable = ['event_id', 'position', 'title', 'vice_title', 'follow_up_of'];

    protected $casts = [
        'voting_opened_at' => 'datetime',
        'closes_at' => 'datetime',
        'voting_closed_at' => 'datetime',
        'declared_at' => 'datetime',
        'ballots' => 'integer',
        'nominations_open' => 'boolean',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function nominees(): HasMany
    {
        return $this->hasMany(FloorNominee::class, 'round_id')->orderBy('id');
    }

    /** Names members put forward: [['name' => 'Ada Obi', 'count' => 4], ...], most nominated first. */
    public function nominationSummary(): array
    {
        return \Illuminate\Support\Facades\DB::table('floor_nominations')->where('round_id', $this->id)
            ->selectRaw('normalized_name, MIN(name) as name, COUNT(*) as count')
            ->groupBy('normalized_name')->orderByDesc('count')->orderBy('normalized_name')->get()
            ->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->count])->all();
    }

    /** Voting is open right now (the countdown, if any, hasn't run out). */
    public function acceptsVotes(): bool
    {
        return $this->status === self::VOTING && ($this->closes_at === null || $this->closes_at->isFuture());
    }

    /**
     * Vote counts may be shown: voting has finished in this round, or the event shows
     * live counts (the floor_live_counts setting) and the vote is on.
     */
    public function countsVisible(bool $liveCounts = false): bool
    {
        return in_array($this->status, [self::CLOSED, self::DECLARED], true)
            || ($liveCounts && $this->status === self::VOTING);
    }
}
