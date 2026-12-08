<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BallotReceipt;
use App\Models\Candidate;
use App\Models\Category;
use App\Models\Event;
use App\Models\User;
use App\Policies\EventPolicy;
use App\Support\AccountLogger;
use App\Support\Audit;
use App\Support\EventPurger;
use App\Support\Templates;
use App\Support\Timeline;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    private const VISIBILITY_LABELS = [
        Event::RESULTS_LIVE => 'live',
        Event::RESULTS_AFTER_CLOSE => 'after voting closes',
        Event::RESULTS_PRIVATE => 'organiser only',
    ];

    private const BRAND_DIR = 'branding';

    /** New accounts create events only once the platform admin has approved them. */
    private function ensureApproved(?User $user): void
    {
        if ($user && $user->awaiting_approval) {
            abort(response()->json([
                'message' => 'Your account is waiting for approval. You can create events once it is approved.',
                'awaiting_approval' => true,
            ], 403));
        }
    }

    /** Counts shown on the dashboard for each event. */
    private function counts(): array
    {
        return [
            'categories',
            'candidates',
            'voters',
            'voters as voted_count' => fn ($q) => $q->whereNotNull('used_at'),
            'members',
        ];
    }

    /** Event as the dashboard sees it: plus this user's role and abilities. */
    private function present(Event $event, User $user): Event
    {
        $event->setAttribute('my_role', EventPolicy::roleOf($user, $event));
        $event->setAttribute('abilities', EventPolicy::abilitiesOf($user, $event));
        // Name only: never serialise the owner's user record.
        $event->setAttribute('owner_name', $event->relationLoaded('user') ? $event->user?->name : $event->user()->value('name'));
        return $event;
    }

    /**
     * The closing time must not be before the opening time. Either bound may be
     * empty (open immediately / no fixed end), which Laravel's after_or_equal rule
     * does not handle, so the check is done here.
     */
    private function ensureValidWindow(mixed $start, mixed $end): void
    {
        if ($start && $end && Carbon::parse($end)->lt(Carbon::parse($start))) {
            throw ValidationException::withMessages([
                'ends_at' => ['The closing time must be after the opening time.'],
            ]);
        }
    }

    public function templates()
    {
        return response()->json(Templates::catalogue());
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $events = Event::accessibleBy($user)
            ->with('user')
            ->withCount($this->counts())
            ->latest()
            ->get();
        $events->each(fn (Event $e) => $this->present($e, $user)->unsetRelation('user'));

        return response()->json($events);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'results_visibility' => ['nullable', Rule::in(Event::RESULTS_OPTIONS)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'template' => ['nullable', Rule::in(array_keys(Templates::all()))],
            'mode' => ['nullable', Rule::in([Event::MODE_STANDARD, Event::MODE_FLOOR])],
        ]);
        $this->ensureApproved($request->user());
        // A floor election has no ballot template and no fixed end: the organiser ends the meeting.
        if (($data['mode'] ?? null) === Event::MODE_FLOOR) {
            $data['template'] = null;
            $data['ends_at'] = null;
            $data['results_visibility'] = Event::RESULTS_PRIVATE;
        }
        $this->ensureValidWindow($data['starts_at'] ?? null, $data['ends_at'] ?? null);
        $template = isset($data['template']) ? Templates::all()[$data['template']] : [];

        $event = DB::transaction(function () use ($request, $data, $template) {
            $event = Event::create([
                'user_id' => $request->user()->id,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'link_token' => Str::uuid()->toString(),
                'mode' => $data['mode'] ?? Event::MODE_STANDARD,
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'results_visibility' => $data['results_visibility'] ?? $template['results_visibility'] ?? Event::RESULTS_AFTER_CLOSE,
            ]);
            if (isset($data['template'])) {
                Templates::apply($event, $data['template']);
            }
            return $event;
        });
        Audit::log($event, 'event.created', ($event->isFloor() ? "Floor election “{$event->name}” created" : "Event “{$event->name}” created") . (isset($data['template']) ? " from the “{$template['name']}” template" : ''));

        return response()->json($this->present($event->loadCount($this->counts()), $request->user()), 201);
    }

    public function show(Request $request, Event $event)
    {
        Gate::authorize('view', $event);
        // Voters are fetched separately (GET /events/{id}/voters): an event can have thousands.
        $event->load(['categories', 'candidates'])->loadCount($this->counts());
        return response()->json($this->present($event, $request->user()));
    }

    public function update(Request $request, Event $event)
    {
        Gate::authorize('manage', $event);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'results_visibility' => ['sometimes', Rule::in(Event::RESULTS_OPTIONS)],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            // Scheduled email reminder to voters who haven't voted.
            'reminder_at' => ['sometimes', 'nullable', 'date'],
            'nominations_enabled' => ['sometimes', 'boolean'],
            'nominations_ends_at' => ['sometimes', 'nullable', 'date'],
        ]);
        // Floor elections: only the name, description and start; the meeting is ended from its control screen.
        if ($event->isFloor()) {
            $data = array_intersect_key($data, array_flip(['name', 'description', 'starts_at']));
        }
        // Compare against the stored value for whichever bound was not sent.
        $start = array_key_exists('starts_at', $data) ? $data['starts_at'] : $event->starts_at;
        $end = array_key_exists('ends_at', $data) ? $data['ends_at'] : $event->ends_at;
        $this->ensureValidWindow($start, $end);

        $before = $event->only(['name', 'results_visibility', 'starts_at', 'ends_at', 'reminder_at', 'nominations_enabled']) + ['status' => $event->status];

        // Scheduled reminder. Clearing it is always allowed.
        if (! empty($data['reminder_at'])) {
            $at = Carbon::parse($data['reminder_at']);
            if ($at->isPast()) {
                throw ValidationException::withMessages(['reminder_at' => ['Choose a reminder time in the future.']]);
            }
            if ($end && $at->gte(Carbon::parse($end))) {
                throw ValidationException::withMessages(['reminder_at' => ['The reminder must be sent before voting closes.']]);
            }
        }
        if (array_key_exists('reminder_at', $data)) {
            $event->reminder_sent_at = null;
        }

        if (! empty($data['nominations_ends_at']) && $start && Carbon::parse($data['nominations_ends_at'])->gt(Carbon::parse($start))) {
            throw ValidationException::withMessages(['nominations_ends_at' => ['Nominations must close before voting opens.']]);
        }

        $event->fill($data)->save();
        $event = $event->fresh();
        $this->auditChanges($event, $before);

        return response()->json($this->present($event->loadCount($this->counts()), $request->user()));
    }

    /** The event's own logo, shown on the voting, nominations and results pages, report and ballot PDF. */
    public function logo(Request $request, Event $event)
    {
        Gate::authorize('manage', $event);
        $request->validate([
            'logo' => ['required_without:remove_logo', 'nullable', File::image()->max('2mb')],
            'remove_logo' => ['sometimes', 'boolean'],
        ], ['logo.required_without' => 'Choose an image for the logo.']);

        self::deleteLogoFile($event->brand_logo_path);
        $event->brand_logo_path = $request->hasFile('logo') ? $this->storeLogo($request->file('logo')) : null;
        $event->save();
        Audit::log($event, 'event.logo', $event->brand_logo_path ? 'Event logo updated' : 'Event logo removed');

        return response()->json($this->present($event->loadCount($this->counts()), $request->user()));
    }

    /** Deleting is permanent, so the owner confirms with their password. */
    public function destroy(Request $request, Event $event)
    {
        Gate::authorize('own', $event);
        $request->validate(
            ['password' => ['required', 'string', 'current_password:sanctum']],
            ['password.required' => 'Enter your password to delete this event.', 'password.current_password' => 'That password is incorrect.'],
        );
        // Into the bin: gone from the account and its links at once; the platform admin can
        // restore it for 30 days, then it's removed for good with its files.
        $event->delete();
        Audit::log($event, 'event.deleted', 'Event deleted by ' . $request->user()->name);
        AccountLogger::record('event.deleted', "Event deleted: “{$event->name}” (in the bin for " . EventPurger::KEEP_DAYS . ' days)', $event->user, $request->user());
        return response()->json(['message' => 'Deleted']);
    }

    /**
     * Copy an event's ballot (settings, categories, pick limits, candidates with
     * descriptions and photos) into a new draft. Voters, codes, totals and the
     * activity log are never copied; dates are cleared so it can be rescheduled.
     */
    public function duplicate(Request $request, Event $event)
    {
        Gate::authorize('manage', $event);
        $this->ensureApproved($request->user());
        $event->load(['categories', 'candidates']);

        $copy = DB::transaction(function () use ($request, $event) {
            $copy = Event::create([
                'user_id' => $request->user()->id,
                'name' => Str::limit($event->name, 245, '') . ' (copy)',
                'description' => $event->description,
                'link_token' => Str::uuid()->toString(),
                'mode' => $event->mode,
                'results_visibility' => $event->results_visibility,
                'starts_at' => null,
                'ends_at' => null,
            ]);

            $categoryMap = [];
            foreach ($event->categories as $category) {
                $categoryMap[$category->id] = Category::create([
                    'event_id' => $copy->id,
                    'name' => $category->name,
                    'max_choices' => $category->max_choices,
                    'shuffle_candidates' => $category->shuffle_candidates,
                ])->id;
            }
            foreach ($event->candidates as $candidate) {
                if (! isset($categoryMap[$candidate->category_id])) {
                    continue;
                }
                Candidate::create([
                    'event_id' => $copy->id,
                    'category_id' => $categoryMap[$candidate->category_id],
                    'name' => $candidate->name,
                    'description' => $candidate->description,
                    'image_path' => CandidateController::copyImage($candidate->image_path),
                ]);
            }

            // Floor election: the list of posts (not the nominees or votes).
            if ($event->isFloor()) {
                foreach ($event->rounds()->whereNull('follow_up_of')->get() as $i => $round) {
                    \App\Models\FloorRound::create(['event_id' => $copy->id, 'position' => $i + 1, 'title' => $round->title, 'vice_title' => $round->vice_title]);
                }
            }

            return $copy;
        });

        Audit::log($copy, 'event.created', "Event created as a copy of “{$event->name}”");

        return response()->json($this->present($copy->loadCount($this->counts()), $request->user()), 201);
    }

    public function link(Event $event)
    {
        Gate::authorize('view', $event);
        $frontend = rtrim(config('app.frontend_url'), '/');
        return response()->json([
            'token' => $event->link_token,
            'public_url' => $event->votingUrl(),
            'results_url' => "{$frontend}/event/{$event->link_token}/results",
        ]);
    }

    /** Organiser activity log, newest first. */
    public function activity(Event $event)
    {
        Gate::authorize('view', $event);
        $logs = $event->auditLogs()->with('user:id,name')->latest('created_at')->latest('id')->limit(500)->get();
        return response()->json($logs);
    }

    /** Organisers can always see the tally, whatever the public visibility setting. */
    public function adminResults(Event $event)
    {
        Gate::authorize('view', $event);
        return response()->json($this->buildResults($event));
    }

    public function publicShow(string $token)
    {
        $event = Event::publicToken($token)->firstOrFail();

        // Not open yet / already closed: tell the client why, without exposing the ballot.
        if (! $event->isOpen()) {
            return response()->json([
                'message' => $event->status === Event::STATUS_UPCOMING
                    ? __('Voting has not started yet.')
                    : __('Voting has ended.'),
                'name' => $event->name,
                'status' => $event->status,
                'starts_at' => $event->starts_at,
                'ends_at' => $event->ends_at,
                'results_public' => $event->resultsArePublic(),
                'brand' => $this->publicBrand($event),
                'nominations_open' => $event->nominationsOpen(),
            ], 403);
        }

        $event->load([
            'categories:id,event_id,name,max_choices,shuffle_candidates',
            'candidates:id,event_id,category_id,name,description,image_path',
        ]);

        // Shuffled categories: a fresh random order for every ballot that is opened.
        $shuffled = $event->categories->where('shuffle_candidates', true)->pluck('id')->flip();
        $candidates = $event->candidates->groupBy('category_id')
            ->flatMap(fn ($group, $categoryId) => isset($shuffled[$categoryId]) ? $group->shuffle() : $group)
            ->values();

        return response()->json([
            'id' => $event->id,
            'name' => $event->name,
            'description' => $event->description,
            'starts_at' => $event->starts_at,
            'ends_at' => $event->ends_at,
            'status' => $event->status,
            'results_visibility' => $event->results_visibility,
            'brand' => $this->publicBrand($event),
            'categories' => $event->categories->map->only(['id', 'event_id', 'name', 'max_choices']),
            'candidates' => $candidates,
        ]);
    }

    /** Public results page, subject to the event's results visibility. */
    public function results(string $token)
    {
        $event = Event::publicToken($token)->firstOrFail();

        if (! $event->resultsArePublic()) {
            return response()->json([
                'message' => $event->results_visibility === Event::RESULTS_PRIVATE
                    ? __('The organiser has chosen not to publish these results.')
                    : __('Results will be published when voting closes.'),
                'visibility' => $event->results_visibility,
                'event' => [
                    'name' => $event->name,
                    'status' => $event->status,
                    'starts_at' => $event->starts_at,
                    'ends_at' => $event->ends_at,
                    'brand' => $this->publicBrand($event),
                ],
            ], 403);
        }

        return response()->json($this->buildResults($event));
    }

    /**
     * A candidate's photo through the API (with CORS headers), so campaign
     * cards can draw it onto a canvas and the image can still be downloaded.
     */
    public function candidatePhoto(string $token, int $candidate)
    {
        $event = Event::publicToken($token)->firstOrFail();
        $c = \App\Models\Candidate::where('event_id', $event->id)->findOrFail($candidate);
        $path = $c->image_path ? realpath(public_path($c->image_path)) : false;
        abort_unless($path && str_starts_with($path, realpath(public_path())) && is_file($path), 404);

        return response()->file($path, ['Cache-Control' => 'public, max-age=3600']);
    }

    /** Voters check that their ballot was counted, using the receipt shown after voting. */
    public function checkReceipt(Request $request, string $token)
    {
        $data = $request->validate(['receipt' => ['required', 'string', 'max:40']]);
        $event = Event::publicToken($token)->firstOrFail();

        $receipt = BallotReceipt::where('event_id', $event->id)
            ->where('code_hash', BallotReceipt::hash($event->id, $data['receipt']))
            ->first();

        return $receipt
            ? response()->json([
                'valid' => true,
                // Minute precision only.
                'counted_at' => $receipt->created_at->startOfMinute(),
                'message' => __('This ballot was received and counted.'),
            ])
            : response()->json(['valid' => false, 'message' => __('No ballot with this receipt was found for this event. Check the code and try again.')], 404);
    }

    // ------------------------------------------------------------------ helpers

    /** The event's logo for the public pages, or null. */
    private function publicBrand(Event $event): ?array
    {
        return $event->brand_logo_path ? ['logo_url' => $event->brand_logo_url] : null;
    }

    private function buildResults(Event $event): array
    {
        $categories = $event->categories()
            ->with(['candidates' => fn ($q) => $q->select(['id', 'category_id', 'name', 'description', 'image_path', 'votes'])])
            ->orderBy('id')
            ->get();

        $totalVotes = 0;
        $results = $categories->map(function ($category) use (&$totalVotes) {
            $tally = \App\Support\Tally::category($category, $category->candidates);
            $position = array_flip($tally['order']);
            $candidates = $category->candidates
                ->map(fn ($c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'description' => $c->description,
                    'image_url' => $c->image_url,
                    'votes' => (int) $c->votes,
                ])
                ->sortBy(fn ($c) => $position[$c['id']] ?? PHP_INT_MAX)
                ->values();
            $totalVotes += $candidates->sum('votes');
            $leaderId = $tally['winners'][0] ?? null;

            return [
                'id' => $category->id,
                'name' => $category->name,
                'max_choices' => $category->max_choices,
                // Ballots that answered this category: the base for "% of voters".
                'ballots' => (int) $category->ballots,
                'winners' => $tally['winners'],
                'candidates' => $candidates,
                'leader' => $leaderId ? $candidates->firstWhere('id', $leaderId) : $candidates->first(),
            ];
        });

        return [
            'event' => [
                'id' => $event->id,
                'name' => $event->name,
                'status' => $event->status,
                'starts_at' => $event->starts_at,
                'ends_at' => $event->ends_at,
                'results_visibility' => $event->results_visibility,
                'brand' => $this->publicBrand($event),
            ],
            'stats' => [
                'total_votes' => $totalVotes,
                'total_voters' => $event->voters()->count(),
                'voted' => $event->voters()->whereNotNull('used_at')->count(),
                'total_candidates' => $event->candidates()->count(),
            ],
            // Transparency: how many organiser changes happened after voting began.
            'integrity' => [
                // Edits to the ballot itself (candidates, categories) once votes existed; not settings, certification etc.
                'changes_during_voting' => $event->auditLogs()->where('during_voting', true)
                    ->where(fn ($q) => $q->where('action', 'like', 'candidate.%')->orWhere('action', 'like', 'category.%'))
                    ->count(),
                // Test-run resets (when, by whom): never hidden.
                'votes_reset' => VoteResetController::history($event),
            ],
            'timeline' => Timeline::for($event),
            'categories' => $results,
        ];
    }

    private function auditChanges(Event $event, array $before): void
    {
        $fmt = fn ($d) => $d ? Carbon::parse($d)->toDayDateTimeString() : 'none';

        if ($before['status'] === Event::STATUS_ACTIVE && $event->status === Event::STATUS_COMPLETED) {
            Audit::log($event, 'event.closed', 'Voting was closed early');
        } else {
            if ((string) $before['starts_at'] !== (string) $event->starts_at) {
                Audit::log($event, 'event.window', "Opening time changed: {$fmt($before['starts_at'])} → {$fmt($event->starts_at)}");
            }
            if ((string) $before['ends_at'] !== (string) $event->ends_at) {
                Audit::log($event, 'event.window', "Closing time changed: {$fmt($before['ends_at'])} → {$fmt($event->ends_at)}");
            }
        }
        if ($before['name'] !== $event->name) {
            Audit::log($event, 'event.renamed', "Event renamed: “{$before['name']}” → “{$event->name}”");
        }
        if ($before['results_visibility'] !== $event->results_visibility) {
            Audit::log($event, 'event.visibility', 'Results visibility changed: '
                . self::VISIBILITY_LABELS[$before['results_visibility']] . ' → ' . self::VISIBILITY_LABELS[$event->results_visibility]);
        }
        if ((bool) $before['nominations_enabled'] !== (bool) $event->nominations_enabled) {
            Audit::log($event, 'event.feature', 'Nominations' . ($event->nominations_enabled ? ' switched on' : ' switched off'));
        }
        if ((string) $before['reminder_at'] !== (string) $event->reminder_at) {
            Audit::log($event, 'event.reminder', $event->reminder_at
                ? "Reminder scheduled for {$fmt($event->reminder_at)}"
                : 'Scheduled reminder cancelled');
        }
    }

    private function storeLogo(UploadedFile $file): string
    {
        $ext = $file->extension() ?: 'png';
        $filename = Str::lower(Str::random(16)) . '.' . $ext;
        $dest = public_path(self::BRAND_DIR);
        Filesystem::ensureDirectoryExists($dest);
        $file->move($dest, $filename);

        return self::BRAND_DIR . '/' . $filename;
    }

    public static function deleteLogoFile(?string $path): void
    {
        if ($path && str_starts_with($path, self::BRAND_DIR . '/') && Filesystem::exists(public_path($path))) {
            Filesystem::delete(public_path($path));
        }
    }
}
