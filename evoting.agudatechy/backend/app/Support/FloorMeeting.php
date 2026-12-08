<?php

namespace App\Support;

use App\Events\FloorChanged;
use App\Models\Event;
use App\Models\FloorNominee;
use App\Models\FloorRound;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

use function Illuminate\Support\defer;

/**
 * A floor election's state, as the organiser's control screen and the members' phones
 * see it. Vote counts appear only once a round's voting has finished, for everyone.
 */
class FloorMeeting
{
    /** Phones poll the public state; a short cache makes a full hall cost almost nothing. */
    private const PUBLIC_CACHE_SECONDS = 2;

    /** not_started | open | ended */
    public static function phase(Event $event): string
    {
        return match ($event->status) {
            Event::STATUS_UPCOMING => 'not_started',
            Event::STATUS_COMPLETED => 'ended',
            default => 'open',
        };
    }

    /**
     * A countdown that has run out closes its round, even if the organiser's screen is
     * asleep. Conditional update, so only one request closes it (and sends the signal).
     */
    public static function closeExpired(Event $event): void
    {
        $expired = FloorRound::where('event_id', $event->id)->where('status', FloorRound::VOTING)
            ->whereNotNull('closes_at')->where('closes_at', '<=', now())->get();
        foreach ($expired as $round) {
            $closed = FloorRound::whereKey($round->id)->where('status', FloorRound::VOTING)
                ->update(['status' => FloorRound::CLOSED, 'voting_closed_at' => $round->closes_at, 'updated_at' => now()]);
            if ($closed) {
                Audit::log($event, 'floor.closed', "Voting closed for “{$round->title}” (countdown ended): {$round->ballots} ballot" . ($round->ballots === 1 ? '' : 's'));
                self::autoDeclare($event, $round);
                self::changed($event);
            }
        }
    }

    /**
     * Straight after voting closes: 1st takes the post, 2nd the vice. A tie that decides
     * either (or no votes at all) is left for the organiser, who can also change any
     * result later (e.g. a refusal). Conditional update, so it happens once.
     */
    public static function autoDeclare(Event $event, FloorRound $round): bool
    {
        $nominees = FloorNominee::where('round_id', $round->id)->orderByDesc('votes')->orderBy('id')->get();
        $votes = $nominees->map(fn (FloorNominee $n) => (int) $n->votes)->all();
        if (count($votes) < 2 || $votes[0] === $votes[1]) {
            return false; // tie for 1st, or nobody voted
        }
        $viceId = null;
        if ($round->vice_title) {
            if (isset($votes[2]) && $votes[1] === $votes[2]) {
                return false; // tie for 2nd: who becomes the vice is the organiser's call
            }
            $viceId = $nominees[1]->id;
        }

        $declared = FloorRound::whereKey($round->id)->where('status', FloorRound::CLOSED)->update([
            'status' => FloorRound::DECLARED,
            'winner_nominee_id' => $nominees[0]->id,
            'vice_nominee_id' => $viceId,
            'declared_at' => now(),
            'updated_at' => now(),
        ]);
        if ($declared) {
            Audit::log($event, 'floor.declared', "Result declared automatically. {$round->title}: {$nominees[0]->name}"
                . ($round->vice_title ? "; {$round->vice_title}: {$nominees[1]->name}" : ''));
        }

        return (bool) $declared;
    }

    /** Tell phones and screens to fetch the state again (after the response; never fails the request). */
    public static function changed(Event $event): void
    {
        Cache::forget(self::cacheKey($event));
        $id = $event->id;
        defer(function () use ($id) {
            try {
                event(new FloorChanged($id));
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    private static function cacheKey(Event $event): string
    {
        return "floor-state:{$event->id}";
    }

    /** @return Collection<int, FloorRound> */
    private static function rounds(Event $event): Collection
    {
        return FloorRound::where('event_id', $event->id)->with('nominees')->orderBy('position')->orderBy('id')->get();
    }

    /** Names declared as a post or vice so far: [normalized name => "Chairman (round 1)"]. */
    public static function elected(Event $event, ?int $exceptRoundId = null): array
    {
        $out = [];
        foreach (self::rounds($event) as $round) {
            if ($round->status !== FloorRound::DECLARED || $round->id === $exceptRoundId || $round->follow_up_of) {
                continue;
            }
            foreach ([[$round->winner_nominee_id, $round->title], [$round->vice_nominee_id, $round->vice_title]] as [$id, $post]) {
                $nominee = $id ? $round->nominees->firstWhere('id', $id) : null;
                if ($nominee && $post) {
                    $out[$nominee->normalized_name] ??= ['name' => $nominee->name, 'post' => $post, 'round_id' => $round->id];
                }
            }
        }

        return $out;
    }

    private static function nomineeRows(FloorRound $round, bool $liveCounts): array
    {
        $visible = $round->countsVisible($liveCounts);

        return $round->nominees->map(fn (FloorNominee $n) => [
            'id' => $n->id,
            'name' => $n->name,
            'votes' => $visible ? $n->votes : null,
        ])->values()->all();
    }

    /** The organiser's control screen (and the projector, which the organiser opens). */
    public static function organiserState(Event $event): array
    {
        self::closeExpired($event);
        $rounds = self::rounds($event);

        return [
            'event' => $event->only(['id', 'name', 'description', 'link_token', 'mode', 'floor_live_counts', 'starts_at', 'ends_at', 'status', 'brand_logo_url']),
            'phase' => self::phase($event),
            'voters_total' => $event->voters()->count(),
            'voted_total' => $event->voters()->whereNotNull('used_at')->count(),
            'current_round_id' => $rounds->firstWhere('status', FloorRound::VOTING)?->id,
            'rounds' => $rounds->map(fn (FloorRound $r) => [
                'id' => $r->id,
                'position' => $r->position,
                'title' => $r->title,
                'vice_title' => $r->vice_title,
                'status' => $r->status,
                'nominations_open' => $r->nominations_open,
                // Names members put forward (the organiser decides who goes on the ballot).
                'nominations' => $r->nominationSummary(),
                'follow_up_of' => $r->follow_up_of,
                'voting_opened_at' => $r->voting_opened_at,
                'closes_at' => $r->closes_at,
                'voting_closed_at' => $r->voting_closed_at,
                'ballots' => $r->ballots,
                'winner_nominee_id' => $r->winner_nominee_id,
                'vice_nominee_id' => $r->vice_nominee_id,
                'declared_at' => $r->declared_at,
                'nominees' => self::nomineeRows($r, (bool) $event->floor_live_counts),
            ])->values()->all(),
            'elected' => array_values(self::elected($event)),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /** What members' phones see: the open round's nominees (no counts) and every declared result. */
    public static function publicState(Event $event): array
    {
        self::closeExpired($event);

        return Cache::remember(self::cacheKey($event), self::PUBLIC_CACHE_SECONDS, function () use ($event) {
            $rounds = self::rounds($event);
            $current = $rounds->firstWhere('status', FloorRound::VOTING);
            $name = fn (FloorRound $r, ?int $id) => $id ? $r->nominees->firstWhere('id', $id)?->name : null;

            return [
                'event' => [
                    'id' => $event->id, // for the live-updates channel
                    'name' => $event->name,
                    'description' => $event->description,
                    'brand_logo_url' => $event->brand_logo_url,
                    'starts_at' => $event->starts_at,
                    'live_counts' => (bool) $event->floor_live_counts,
                ],
                'phase' => self::phase($event),
                'current_round' => $current ? [
                    'id' => $current->id,
                    'title' => $current->title,
                    'vice_title' => $current->vice_title,
                    'closes_at' => $current->closes_at,
                    // Live counts (if the organiser turned them on): totals only, never who voted how.
                    'ballots' => $event->floor_live_counts ? $current->ballots : null,
                    'nominees' => $current->nominees->map(fn (FloorNominee $n) => ['id' => $n->id, 'name' => $n->name]
                        + ($event->floor_live_counts ? ['votes' => $n->votes] : []))->values()->all(),
                ] : null,
                // Posts members can nominate for right now.
                'nominating' => $rounds->filter(fn (FloorRound $r) => $r->status === FloorRound::DRAFT && $r->nominations_open)
                    ->map(fn (FloorRound $r) => ['id' => $r->id, 'title' => $r->title, 'vice_title' => $r->vice_title])->values()->all(),
                // Rounds whose voting has finished but whose result isn't declared yet.
                'awaiting' => $rounds->where('status', FloorRound::CLOSED)->map(fn (FloorRound $r) => ['id' => $r->id, 'title' => $r->title])->values()->all(),
                'declared' => $rounds->where('status', FloorRound::DECLARED)->map(fn (FloorRound $r) => [
                    'id' => $r->id,
                    'title' => $r->title,
                    'vice_title' => $r->vice_title,
                    'winner' => $name($r, $r->winner_nominee_id),
                    'vice' => $name($r, $r->vice_nominee_id),
                    'ballots' => $r->ballots,
                    'nominees' => $r->nominees->sortByDesc('votes')->map(fn (FloorNominee $n) => ['name' => $n->name, 'votes' => $n->votes])->values()->all(),
                ])->values()->all(),
                'server_time' => now()->toIso8601String(),
            ];
        });
    }
}
