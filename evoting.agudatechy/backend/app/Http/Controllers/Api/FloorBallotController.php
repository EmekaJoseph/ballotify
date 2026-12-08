<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\FloorNominee;
use App\Models\FloorRound;
use App\Models\Voter;
use App\Support\BallotRejected;
use App\Support\CodeGuard;
use App\Support\FloorBallotBox;
use App\Support\FloorMeeting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Members' side of a floor election (no sign-in): the meeting state, checking a code, voting. */
class FloorBallotController extends Controller
{
    private function event(string $token): Event
    {
        return Event::publicToken($token, Event::MODE_FLOOR)->firstOrFail();
    }

    public function state(string $token)
    {
        return response()->json(FloorMeeting::publicState($this->event($token)));
    }

    /** Check a code once; it then works for every round. Returns the rounds it has voted in. */
    public function code(Request $request, string $token)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64']]);
        $event = $this->event($token);
        if ($blocked = CodeGuard::blocked($request, $event)) {
            return $blocked;
        }
        $voter = Voter::where('event_id', $event->id)->where('code', VoterController::normalizeCode($data['code']))->first(['id', 'name']);
        if (! $voter) {
            CodeGuard::miss($request, $event);
            return response()->json(['valid' => false, 'message' => 'Invalid voting code.'], 422);
        }
        CodeGuard::ok($request, $event);

        return response()->json([
            'valid' => true,
            'name' => $voter->name,
            'voted_round_ids' => DB::table('floor_round_voters')->where('voter_id', $voter->id)->pluck('round_id')->map(fn ($id) => (int) $id)->values(),
            'nominated_round_ids' => DB::table('floor_round_nominators')->where('voter_id', $voter->id)->pluck('round_id')->map(fn ($id) => (int) $id)->values(),
        ]);
    }

    /** Put a name forward for a post. One per code per post; the organiser decides who goes on the ballot. */
    public function nominate(Request $request, string $token)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'round_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
        ]);
        $event = $this->event($token);
        if ($blocked = CodeGuard::blocked($request, $event)) {
            return $blocked;
        }
        if (! $event->isOpen()) {
            return response()->json(['message' => 'Voting isn’t open.'], 403);
        }
        $name = FloorNominee::clean($data['name']);
        if (mb_strlen($name) < 2) {
            return response()->json(['message' => 'Enter the person’s name.', 'errors' => ['name' => ['Enter the person’s name.']]], 422);
        }

        $result = DB::transaction(function () use ($event, $data, $name) {
            $round = FloorRound::where('event_id', $event->id)->whereKey($data['round_id'])->lockForUpdate()->first();
            if (! $round || $round->status !== FloorRound::DRAFT || ! $round->nominations_open) {
                return 'closed';
            }
            $voter = Voter::where('event_id', $event->id)->where('code', VoterController::normalizeCode($data['code']))->first(['id']);
            if (! $voter) {
                return 'code';
            }
            if (! DB::table('floor_round_nominators')->insertOrIgnore(['round_id' => $round->id, 'voter_id' => $voter->id])) {
                return 'used';
            }
            DB::table('floor_nominations')->insert([
                'round_id' => $round->id, 'name' => $name, 'normalized_name' => FloorNominee::normalize($name), 'created_at' => now(),
            ]);

            return 'ok';
        }, 3);

        if ($result === 'code') {
            CodeGuard::miss($request, $event);
            return response()->json(['message' => 'Invalid voting code.'], 422);
        }
        if ($result !== 'ok') {
            return response()->json(['message' => $result === 'used'
                ? 'You have already nominated someone for this post.'
                : 'Nominations for this post have closed.'], 409);
        }

        // The organiser's screen refreshes its list of names (private channel only).
        $eventId = $event->id;
        \Illuminate\Support\defer(function () use ($eventId) {
            try {
                event(new \App\Events\VoteCast($eventId, false));
            } catch (\Throwable $e) {
                report($e);
            }
        });

        return response()->json(['message' => 'Nomination received']);
    }

    public function vote(Request $request, string $token)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'round_id' => ['required', 'integer'],
            'nominee_id' => ['required', 'integer'],
        ]);
        $event = $this->event($token);
        if ($blocked = CodeGuard::blocked($request, $event)) {
            return $blocked;
        }

        try {
            FloorBallotBox::cast($event, $data['code'], (int) $data['round_id'], (int) $data['nominee_id']);
        } catch (BallotRejected $e) {
            if ($e->unknownCode) {
                CodeGuard::miss($request, $event);
            }
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json(['message' => 'Vote recorded']);
    }
}
