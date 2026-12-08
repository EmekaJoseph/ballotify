<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\FloorNominee;
use App\Models\FloorRound;
use App\Support\Audit;
use App\Support\FloorMeeting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Running a floor election (organiser side): posts are voted on one round at a time,
 * with 2–3 nominees typed in at the meeting. Owner and editors run it; everyone on
 * the event's team can watch. Normal events get a 404 here.
 */
class FloorController extends Controller
{
    private function floorEvent(Event $event, string $ability): void
    {
        Gate::authorize($ability, $event);
        abort_unless($event->isFloor(), 404);
    }

    /** Changes to rounds need the meeting to be running (not ended, not before its start). */
    private function ensureMeetingOpen(Event $event): void
    {
        if (! $event->isOpen()) {
            abort(response()->json(['message' => $event->status === Event::STATUS_COMPLETED
                ? 'Voting has ended. Reopen voting to continue.'
                : 'Voting hasn’t started yet. Change the start time in Settings.'], 409));
        }
    }

    private function conflict(string $message): never
    {
        abort(response()->json(['message' => $message], 409));
    }

    private function state(Event $event)
    {
        return response()->json(FloorMeeting::organiserState($event->fresh()));
    }

    public function show(Event $event)
    {
        $this->floorEvent($event, 'view');

        return $this->state($event);
    }

    // ------------------------------------------------------------------ rounds

    public function storeRound(Request $request, Event $event)
    {
        $this->floorEvent($event, 'manage');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'vice_title' => ['nullable', 'string', 'max:120'],
        ]);
        if ($event->status === Event::STATUS_COMPLETED) {
            $this->conflict('Voting has ended. Reopen voting to add posts.');
        }

        $round = FloorRound::create([
            'event_id' => $event->id,
            'position' => (int) FloorRound::where('event_id', $event->id)->max('position') + 1,
            'title' => FloorNominee::clean($data['title']),
            'vice_title' => filled($data['vice_title'] ?? null) ? FloorNominee::clean($data['vice_title']) : null,
        ]);
        Audit::log($event, 'floor.round_added', "Post added: “{$round->title}”" . ($round->vice_title ? " with vice “{$round->vice_title}”" : ' (no vice)'));
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    public function updateRound(Request $request, Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'vice_title' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);
        if ($round->status !== FloorRound::DRAFT) {
            $this->conflict('This post can’t be changed once voting has started.');
        }
        $before = "{$round->title}" . ($round->vice_title ? " / {$round->vice_title}" : '');
        if (array_key_exists('title', $data)) $round->title = FloorNominee::clean($data['title']);
        if (array_key_exists('vice_title', $data)) $round->vice_title = filled($data['vice_title']) ? FloorNominee::clean($data['vice_title']) : null;
        $round->save();
        Audit::log($event, 'floor.round_renamed', "Post “{$before}” renamed to “{$round->title}" . ($round->vice_title ? " / {$round->vice_title}" : '') . '”');
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    public function destroyRound(Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        if ($round->status !== FloorRound::DRAFT) {
            $this->conflict('A post can only be removed before voting on it starts.');
        }
        $round->delete();
        Audit::log($event, 'floor.round_removed', "Post removed: “{$round->title}”");
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    /**
     * The 2–3 nominees named from the floor. Someone already elected at this meeting
     * is flagged: the organiser must confirm (confirm_elected) to nominate them anyway.
     */
    public function nominees(Request $request, Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        $data = $request->validate([
            'names' => ['required', 'array', 'min:' . FloorRound::MIN_NOMINEES, 'max:' . FloorRound::MAX_NOMINEES],
            'names.*' => ['required', 'string', 'max:120'],
            'confirm_elected' => ['sometimes', 'boolean'],
        ], [
            'names.min' => 'Enter at least :min nominees.',
            'names.max' => 'Enter at most :max nominees.',
        ]);
        if ($round->status !== FloorRound::DRAFT) {
            $this->conflict('Nominees can’t be changed once voting has started.');
        }

        $names = collect($data['names'])->map(fn ($n) => FloorNominee::clean($n))->filter()->values();
        if ($names->count() < FloorRound::MIN_NOMINEES) {
            throw ValidationException::withMessages(['names' => ['Enter at least ' . FloorRound::MIN_NOMINEES . ' nominees.']]);
        }
        if ($names->map(fn ($n) => FloorNominee::normalize($n))->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['names' => ['The same name appears twice.']]);
        }

        $elected = FloorMeeting::elected($event, $round->id);
        $clashes = $names->map(fn ($n) => $elected[FloorNominee::normalize($n)] ?? null)->filter()->values();
        if ($clashes->isNotEmpty() && ! $request->boolean('confirm_elected')) {
            return response()->json([
                'message' => $clashes->map(fn ($c) => "{$c['name']} was already elected {$c['post']}.")->implode(' ') . ' Nominate anyway?',
                'elected' => $clashes,
                'needs_confirmation' => true,
            ], 422);
        }

        DB::transaction(function () use ($round, $names) {
            $round->nominees()->delete();
            foreach ($names as $name) {
                FloorNominee::create(['round_id' => $round->id, 'name' => $name, 'normalized_name' => FloorNominee::normalize($name)]);
            }
        });
        Audit::log($event, 'floor.nominees', "Nominees for “{$round->title}”: " . $names->implode(', ')
            . ($clashes->isNotEmpty() ? ' (nominated although already elected: ' . $clashes->pluck('name')->implode(', ') . ')' : ''));
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    /** Let members put names forward for a post (from their phones), or stop. */
    public function nominations(Request $request, Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        $data = $request->validate(['open' => ['required', 'boolean']]);
        if ($round->status !== FloorRound::DRAFT) {
            $this->conflict('Nominations close when voting on the post starts.');
        }
        if ($data['open']) {
            $this->ensureMeetingOpen($event);
        }
        $round->forceFill(['nominations_open' => $data['open']])->save();
        Audit::log($event, 'floor.nominations', ($data['open'] ? 'Nominations opened' : 'Nominations closed') . " for “{$round->title}”");
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    // ------------------------------------------------------------------ voting

    public function open(Request $request, Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        $data = $request->validate(['minutes' => ['nullable', 'integer', 'min:1', 'max:60']]);
        $this->ensureMeetingOpen($event);
        if ($round->status !== FloorRound::DRAFT) {
            $this->conflict('Voting on this post has already started.');
        }
        $count = $round->nominees()->count();
        if ($count < FloorRound::MIN_NOMINEES || $count > FloorRound::MAX_NOMINEES) {
            $this->conflict('Enter 2 or 3 nominees before starting the vote.');
        }
        $busy = FloorRound::where('event_id', $event->id)->where('status', FloorRound::VOTING)->first();
        if ($busy) {
            $this->conflict("Voting for “{$busy->title}” is still open. Close it first.");
        }

        $round->forceFill([
            'status' => FloorRound::VOTING,
            'nominations_open' => false,
            'voting_opened_at' => now(),
            'closes_at' => ! empty($data['minutes']) ? now()->addMinutes((int) $data['minutes']) : null,
        ])->save();
        Audit::log($event, 'floor.opened', "Voting opened for “{$round->title}”" . (! empty($data['minutes']) ? " ({$data['minutes']}-minute countdown)" : ''));
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    public function close(Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        FloorMeeting::closeExpired($event); // a countdown that already ended closed it
        $round->refresh();
        if ($round->status === FloorRound::VOTING) {
            $closed = FloorRound::whereKey($round->id)->where('status', FloorRound::VOTING)
                ->update(['status' => FloorRound::CLOSED, 'voting_closed_at' => now(), 'updated_at' => now()]);
            if ($closed) {
                $round->refresh();
                Audit::log($event, 'floor.closed', "Voting closed for “{$round->title}”: {$round->ballots} ballot" . ($round->ballots === 1 ? '' : 's'));
                FloorMeeting::autoDeclare($event, $round);
                FloorMeeting::changed($event);
            }
        } elseif ($round->status === FloorRound::DRAFT) {
            $this->conflict('Voting on this post hasn’t started.');
        }

        return $this->state($event);
    }

    /**
     * Declare the result: who takes the post and who the vice. The organiser decides
     * (normally 1st and 2nd; ties and refusals are theirs to settle). Can be re-declared.
     */
    public function declare(Request $request, Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        $ids = $round->nominees()->pluck('id')->all();
        $data = $request->validate([
            'winner_nominee_id' => ['nullable', 'integer', Rule::in($ids)],
            'vice_nominee_id' => ['nullable', 'integer', Rule::in($ids), 'different:winner_nominee_id'],
        ], ['vice_nominee_id.different' => 'The post and the vice must be different people.']);
        if (! in_array($round->status, [FloorRound::CLOSED, FloorRound::DECLARED], true)) {
            $this->conflict('Close the vote before declaring the result.');
        }
        if (! $round->vice_title && ! empty($data['vice_nominee_id'])) {
            throw ValidationException::withMessages(['vice_nominee_id' => ['This post has no vice.']]);
        }

        $redeclared = $round->status === FloorRound::DECLARED;
        $round->forceFill([
            'status' => FloorRound::DECLARED,
            'winner_nominee_id' => $data['winner_nominee_id'] ?? null,
            'vice_nominee_id' => $round->vice_title ? ($data['vice_nominee_id'] ?? null) : null,
            'declared_at' => now(),
        ])->save();

        $names = $round->nominees()->pluck('name', 'id');
        $text = "{$round->title}: " . ($names[$round->winner_nominee_id] ?? 'nobody')
            . ($round->vice_title ? "; {$round->vice_title}: " . ($names[$round->vice_nominee_id] ?? 'nobody') : '');
        Audit::log($event, 'floor.declared', ($redeclared ? 'Result changed. ' : 'Result declared. ') . $text);
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    /** A follow-up vote between some of a round's nominees (e.g. a tie): a new post to vote on. */
    public function followUp(Request $request, Event $event, FloorRound $round)
    {
        $this->floorEvent($event, 'manage');
        $data = $request->validate([
            'nominee_ids' => ['required', 'array', 'min:' . FloorRound::MIN_NOMINEES, 'max:' . FloorRound::MAX_NOMINEES],
            'nominee_ids.*' => ['integer', 'distinct', Rule::in($round->nominees()->pluck('id')->all())],
        ], ['nominee_ids.min' => 'Pick at least 2 nominees for the follow-up vote.']);
        if (! in_array($round->status, [FloorRound::CLOSED, FloorRound::DECLARED], true)) {
            $this->conflict('Close the vote before starting a follow-up.');
        }
        if ($event->status === Event::STATUS_COMPLETED) {
            $this->conflict('Voting has ended. Reopen voting to continue.');
        }

        $followUp = DB::transaction(function () use ($event, $round, $data) {
            $new = FloorRound::create([
                'event_id' => $event->id,
                'position' => (int) FloorRound::where('event_id', $event->id)->max('position') + 1,
                'title' => Str::limit($round->title, 98, '') . ' – follow-up vote',
                'vice_title' => null,
                'follow_up_of' => $round->id,
            ]);
            foreach ($round->nominees()->whereIn('id', $data['nominee_ids'])->get() as $n) {
                FloorNominee::create(['round_id' => $new->id, 'name' => $n->name, 'normalized_name' => $n->normalized_name]);
            }

            return $new;
        });
        Audit::log($event, 'floor.follow_up', "Follow-up vote set up for “{$round->title}”: " . $followUp->nominees()->pluck('name')->implode(', '));
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    // ------------------------------------------------------------------ the meeting

    /** Settings of the floor election: live counts on or off. */
    public function settings(Request $request, Event $event)
    {
        $this->floorEvent($event, 'manage');
        $data = $request->validate(['live_counts' => ['required', 'boolean']]);
        if ((bool) $event->floor_live_counts !== (bool) $data['live_counts']) {
            $event->forceFill(['floor_live_counts' => $data['live_counts']])->save();
            Audit::log($event, 'floor.settings', $data['live_counts']
                ? 'Live counts turned on: everyone sees the votes while a vote is open'
                : 'Live counts turned off: votes are shown once each vote closes');
            FloorMeeting::changed($event);
        }

        return $this->state($event);
    }

    /** End the meeting: no more rounds or votes. Members' phones show the final results. */
    public function end(Event $event)
    {
        $this->floorEvent($event, 'manage');
        $busy = FloorRound::where('event_id', $event->id)->where('status', FloorRound::VOTING)->first();
        if ($busy) {
            $this->conflict("Voting for “{$busy->title}” is still open. Close it first.");
        }
        $now = now();
        $event->forceFill([
            'ends_at' => $now,
            'starts_at' => $event->starts_at && $event->starts_at->gt($now) ? $now : $event->starts_at,
        ])->save();
        Audit::log($event, 'floor.ended', 'Voting ended');
        FloorMeeting::changed($event);

        return $this->state($event);
    }

    public function reopen(Event $event)
    {
        $this->floorEvent($event, 'manage');
        $event->forceFill(['ends_at' => null])->save();
        Audit::log($event, 'floor.reopened', 'Voting reopened');
        FloorMeeting::changed($event);

        return $this->state($event);
    }
}
