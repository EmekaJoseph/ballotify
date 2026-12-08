<?php

namespace App\Support;

use App\Events\VoteCast;
use App\Http\Controllers\Api\VoterController;
use App\Models\Event;
use App\Models\FloorNominee;
use App\Models\FloorRound;
use App\Models\Voter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/**
 * Casting one vote in one round of a floor election. One code = one vote per round.
 * Separate from BallotBox (normal elections), which it does not touch.
 */
class FloorBallotBox
{
    private const LIVE_PING_SECONDS = 3;

    /** @throws BallotRejected with a voter-friendly message and an HTTP status */
    public static function cast(Event $event, string $code, int $roundId, int $nomineeId): void
    {
        if (! $event->isOpen()) {
            throw new BallotRejected($event->status === Event::STATUS_UPCOMING
                ? 'Voting has not started yet.'
                : 'Voting has ended.', 403);
        }

        $result = DB::transaction(function () use ($event, $code, $roundId, $nomineeId) {
            // Locks the round: its countdown and status can't change under this vote.
            $round = FloorRound::where('event_id', $event->id)->whereKey($roundId)->lockForUpdate()->first();
            if (! $round || ! $round->acceptsVotes()) {
                return 'closed';
            }
            $nominee = FloorNominee::where('round_id', $round->id)->whereKey($nomineeId)->first();
            if (! $nominee) {
                return 'nominee';
            }
            $voter = Voter::where('event_id', $event->id)->where('code', VoterController::normalizeCode($code))->first();
            if (! $voter) {
                return 'code';
            }

            // The primary key (round, voter) makes a second vote in this round impossible,
            // even from two phones at the same instant.
            $added = DB::table('floor_round_voters')->insertOrIgnore([
                'round_id' => $round->id, 'voter_id' => $voter->id, 'created_at' => now(),
            ]);
            if (! $added) {
                return 'used';
            }

            // SECRET BALLOT: only the running totals change; nothing records who chose whom.
            FloorNominee::whereKey($nominee->id)->increment('votes');
            FloorRound::whereKey($round->id)->increment('ballots');
            // First vote at this meeting: shows as "voted" in the voters list.
            Voter::whereKey($voter->id)->whereNull('used_at')->update(['used_at' => now()]);

            return 'ok';
        }, 3); // retried if the database refuses one transaction when many vote at once

        match ($result) {
            'closed' => throw new BallotRejected('Voting for this post has closed.', 409),
            'nominee' => throw new BallotRejected('Choose one of the nominees.', 422),
            'code' => throw new BallotRejected(__('Invalid or used code'), 422, unknownCode: true),
            'used' => throw new BallotRejected('You have already voted for this post.', 409),
            default => null,
        };

        // Live counts: phones and the projector are told to refresh, at most every few
        // seconds (a burst of votes is one message, not hundreds). They also poll.
        if ($event->floor_live_counts && Cache::add("floor-live-ping:{$event->id}", 1, self::LIVE_PING_SECONDS)) {
            FloorMeeting::changed($event);
        }

        // The organiser's screen updates its "voted" count. Private channel only: phones
        // aren't told about each vote (it would flood them), only about round changes.
        $eventId = $event->id;
        defer(function () use ($eventId) {
            try {
                event(new VoteCast($eventId, false));
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
}
