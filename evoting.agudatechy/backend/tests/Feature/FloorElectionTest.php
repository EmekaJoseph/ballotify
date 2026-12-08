<?php

use App\Models\Event;
use App\Models\EventMember;
use App\Models\FloorRound;
use App\Models\User;
use App\Models\Voter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/** A floor election with $voters codes (MEMBER01, MEMBER02, ...). */
function makeMeeting(int $voters = 5): array
{
    $owner = User::factory()->create();
    $id = test()->actingAs($owner)->postJson('/api/events', ['name' => 'AGM 2026', 'mode' => 'floor'])
        ->assertCreated()->assertJsonPath('mode', 'floor')->json('id');
    $event = Event::find($id);
    foreach (range(1, $voters) as $i) {
        Voter::create(['event_id' => $id, 'code' => sprintf('MEMBER%02d', $i), 'name' => "Member {$i}"]);
    }

    return [$owner, $event];
}

function floorUrl(Event $e, string $path = ''): string
{
    return "/api/events/{$e->id}/floor{$path}";
}

/** Add a post with nominees and open voting; returns the round id. */
function openRound(User $owner, Event $e, string $title, ?string $vice, array $names, array $extra = []): int
{
    $state = test()->actingAs($owner)->postJson(floorUrl($e, '/rounds'), ['title' => $title, 'vice_title' => $vice])->assertOk()->json();
    $roundId = collect($state['rounds'])->last()['id'];
    test()->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$roundId}/nominees"), ['names' => $names] + $extra)->assertOk();
    test()->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$roundId}/open"))->assertOk();

    return $roundId;
}

function nomineeId(int $roundId, string $name): int
{
    return (int) DB::table('floor_nominees')->where('round_id', $roundId)->where('name', $name)->value('id');
}

function floorVote(Event $e, string $code, int $roundId, int $nomineeId)
{
    return test()->postJson("/api/public/floor/{$e->link_token}/vote", ['code' => $code, 'round_id' => $roundId, 'nominee_id' => $nomineeId]);
}

it('runs a meeting: 1st takes the post, 2nd the vice, 3rd can stand again', function () {
    [$owner, $e] = makeMeeting(5);
    $token = $e->link_token;

    $r1 = openRound($owner, $e, 'Chairman', 'Vice Chairman', ['Ada Obi', 'Bola Ade', 'Chidi Eze']);
    // Phones see the open round's nominees, never counts.
    $this->getJson("/api/public/floor/{$token}")->assertOk()
        ->assertJsonPath('phase', 'open')->assertJsonPath('current_round.title', 'Chairman')
        ->assertJsonCount(3, 'current_round.nominees')->assertJsonMissingPath('current_round.nominees.0.votes');

    foreach (['MEMBER01' => 'Ada Obi', 'MEMBER02' => 'Ada Obi', 'MEMBER03' => 'Ada Obi', 'MEMBER04' => 'Bola Ade', 'MEMBER05' => 'Bola Ade'] as $code => $name) {
        floorVote($e, $code, $r1, nomineeId($r1, $name))->assertOk();
    }

    // While voting: nobody sees counts, the organiser included.
    $this->actingAs($owner)->getJson(floorUrl($e))->assertJsonPath('rounds.0.ballots', 5)->assertJsonPath('rounds.0.nominees.0.votes', null);

    // Closing declares the result by itself: 1st takes the post, 2nd the vice.
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r1}/close"))->assertOk()
        ->assertJsonPath('rounds.0.status', 'declared')->assertJsonPath('rounds.0.nominees.0.votes', 3)
        ->assertJsonPath('rounds.0.winner_nominee_id', nomineeId($r1, 'Ada Obi'))->assertJsonPath('rounds.0.vice_nominee_id', nomineeId($r1, 'Bola Ade'))
        ->assertJsonPath('elected.0.name', 'Ada Obi')->assertJsonPath('elected.1.post', 'Vice Chairman');
    floorVote($e, 'MEMBER01', $r1, nomineeId($r1, 'Ada Obi'))->assertStatus(409);

    // Members now see the result with every nominee's votes.
    $this->getJson("/api/public/floor/{$token}")
        ->assertJsonPath('declared.0.winner', 'Ada Obi')->assertJsonPath('declared.0.vice', 'Bola Ade')
        ->assertJsonPath('declared.0.nominees.0.votes', 3)->assertJsonPath('current_round', null);

    // The 3rd stands again for another post, without any warning.
    $r2 = openRound($owner, $e, 'Secretary', null, ['Chidi Eze', 'Dayo Bello']);
    floorVote($e, 'MEMBER01', $r2, nomineeId($r2, 'Chidi Eze'))->assertOk();

    // Same code, a new round: allowed. The voter shows as voted from their first vote.
    expect(Voter::where('code', 'MEMBER01')->first()->used_at)->not->toBeNull();

    // Ending the meeting closes it for good (until reopened).
    $this->actingAs($owner)->postJson(floorUrl($e, '/end'))->assertStatus(409); // a vote is still open
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r2}/close"))->assertOk();
    $this->actingAs($owner)->postJson(floorUrl($e, '/end'))->assertOk()->assertJsonPath('phase', 'ended');
    $this->getJson("/api/public/floor/{$token}")->assertJsonPath('phase', 'ended');
    $this->actingAs($owner)->postJson(floorUrl($e, '/rounds'), ['title' => 'Treasurer'])->assertStatus(409);
    $this->actingAs($owner)->postJson(floorUrl($e, '/reopen'))->assertOk()->assertJsonPath('phase', 'open');
});

it('allows one vote per code per round, and keeps the ballot secret', function () {
    [$owner, $e] = makeMeeting(2);
    $r = openRound($owner, $e, 'Chairman', null, ['Ada', 'Bola']);

    floorVote($e, 'member01', $r, nomineeId($r, 'Ada'))->assertOk(); // codes are case-insensitive
    floorVote($e, 'MEMBER01', $r, nomineeId($r, 'Bola'))->assertStatus(409)->assertJsonPath('message', 'You have already voted for this post.');
    floorVote($e, 'WRONG999', $r, nomineeId($r, 'Bola'))->assertStatus(422);
    // A nominee from another round is refused.
    floorVote($e, 'MEMBER02', $r, 999999)->assertStatus(422);

    expect(DB::table('floor_nominees')->sum('votes'))->toBe(1)
        ->and(FloorRound::find($r)->ballots)->toBe(1);
    // Nothing records who chose whom.
    expect(Schema::getColumnListing('floor_round_voters'))->toEqualCanonicalizing(['round_id', 'voter_id', 'created_at']);

    // The code check tells the phone which rounds it already voted in.
    $this->postJson("/api/public/floor/{$e->link_token}/code", ['code' => 'MEMBER01'])->assertOk()
        ->assertJsonPath('name', 'Member 1')->assertJsonPath('voted_round_ids', [$r]);
});

it('closes a round by itself when its countdown ends', function () {
    [$owner, $e] = makeMeeting(2);
    $this->actingAs($owner)->postJson(floorUrl($e, '/rounds'), ['title' => 'Chairman']);
    $r = FloorRound::first()->id;
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r}/nominees"), ['names' => ['Ada', 'Bola']]);
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/open"), ['minutes' => 2])->assertOk();

    floorVote($e, 'MEMBER01', $r, nomineeId($r, 'Ada'))->assertOk();
    $this->travel(3)->minutes();
    floorVote($e, 'MEMBER02', $r, nomineeId($r, 'Bola'))->assertStatus(409);
    $this->getJson("/api/public/floor/{$e->link_token}")->assertJsonPath('current_round', null)->assertJsonPath('declared.0.winner', 'Ada');
    expect(FloorRound::find($r)->status)->toBe('declared');
});

it('warns before nominating someone already elected', function () {
    [$owner, $e] = makeMeeting(1);
    $r1 = openRound($owner, $e, 'Chairman', null, ['Ada Obi', 'Bola']);
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r1}/close"));
    // Nobody voted (a tie at 0): the organiser declares.
    expect(FloorRound::find($r1)->status)->toBe('closed');
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r1}/declare"), ['winner_nominee_id' => nomineeId($r1, 'Ada Obi')])->assertOk();

    $this->actingAs($owner)->postJson(floorUrl($e, '/rounds'), ['title' => 'Treasurer']);
    $r2 = FloorRound::where('title', 'Treasurer')->first()->id;
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r2}/nominees"), ['names' => ['ada  obi', 'Chidi']])
        ->assertStatus(422)->assertJsonPath('needs_confirmation', true)->assertJsonPath('elected.0.post', 'Chairman');
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r2}/nominees"), ['names' => ['ada  obi', 'Chidi'], 'confirm_elected' => true])->assertOk();
});

it('checks nominees: 2 or 3, no repeats, fixed once voting starts', function () {
    [$owner, $e] = makeMeeting(1);
    $this->actingAs($owner)->postJson(floorUrl($e, '/rounds'), ['title' => 'Chairman', 'vice_title' => 'Vice']);
    $r = FloorRound::first()->id;

    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/open"))->assertStatus(409); // no nominees yet
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r}/nominees"), ['names' => ['Ada']])->assertStatus(422);
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r}/nominees"), ['names' => ['A', 'B', 'C', 'D']])->assertStatus(422);
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r}/nominees"), ['names' => ['Ada', ' ada ']])->assertStatus(422);
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r}/nominees"), ['names' => ['Ada', 'Bola']])->assertOk();
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/open"))->assertOk();

    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r}/nominees"), ['names' => ['Ada', 'Chidi']])->assertStatus(409);
    $this->actingAs($owner)->deleteJson(floorUrl($e, "/rounds/{$r}"))->assertStatus(409);

    // Only one post is voted on at a time.
    $this->actingAs($owner)->postJson(floorUrl($e, '/rounds'), ['title' => 'Secretary']);
    $r2 = FloorRound::where('title', 'Secretary')->first()->id;
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r2}/nominees"), ['names' => ['Chidi', 'Dayo']]);
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r2}/open"))->assertStatus(409);
});

it('sets up a follow-up vote between tied nominees, and lets the organiser decide', function () {
    [$owner, $e] = makeMeeting(4);
    $r = openRound($owner, $e, 'Chairman', 'Vice Chairman', ['Ada', 'Bola', 'Chidi']);
    floorVote($e, 'MEMBER01', $r, nomineeId($r, 'Ada'))->assertOk();
    floorVote($e, 'MEMBER02', $r, nomineeId($r, 'Ada'))->assertOk();
    floorVote($e, 'MEMBER03', $r, nomineeId($r, 'Bola'))->assertOk();
    floorVote($e, 'MEMBER04', $r, nomineeId($r, 'Chidi'))->assertOk();
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/follow-up"), ['nominee_ids' => [nomineeId($r, 'Bola')]])->assertStatus(422);
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/follow-up"), ['nominee_ids' => [nomineeId($r, 'Bola'), nomineeId($r, 'Chidi')]])->assertStatus(409); // still voting
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/close"))->assertOk()
        ->assertJsonPath('rounds.0.status', 'closed'); // tie for 2nd: the organiser's call

    $state = $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/follow-up"), ['nominee_ids' => [nomineeId($r, 'Bola'), nomineeId($r, 'Chidi')]])
        ->assertOk()->json();
    $follow = collect($state['rounds'])->last();
    expect($follow['title'])->toBe('Chairman – follow-up vote')->and($follow['follow_up_of'])->toBe($r)
        ->and(collect($follow['nominees'])->pluck('name')->all())->toBe(['Bola', 'Chidi']);

    // The organiser declares whoever they decide, and can change it later.
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/declare"), ['winner_nominee_id' => nomineeId($r, 'Ada'), 'vice_nominee_id' => nomineeId($r, 'Ada')])->assertStatus(422);
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/declare"), ['winner_nominee_id' => nomineeId($r, 'Ada'), 'vice_nominee_id' => nomineeId($r, 'Chidi')])->assertOk();
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/declare"), ['winner_nominee_id' => nomineeId($r, 'Ada')])->assertOk()
        ->assertJsonPath('rounds.0.vice_nominee_id', null);
    expect($e->auditLogs()->where('action', 'floor.declared')->count())->toBe(2);

    // The follow-up settles itself, but isn't a post of its own in "elected so far".
    $f = $follow['id'];
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$f}/open"))->assertOk();
    floorVote($e, 'MEMBER01', $f, nomineeId($f, 'Chidi'))->assertOk();
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$f}/close"))->assertOk()
        ->assertJsonPath('rounds.1.status', 'declared')->assertJsonCount(1, 'elected');
});

it('lets the team watch, but only owners and editors run the meeting', function () {
    [$owner, $e] = makeMeeting(1);
    $viewer = User::factory()->create();
    EventMember::create(['event_id' => $e->id, 'user_id' => $viewer->id, 'email' => $viewer->email, 'role' => 'viewer']);
    $stranger = User::factory()->create();

    $this->actingAs($viewer)->getJson(floorUrl($e))->assertOk();
    $this->actingAs($viewer)->postJson(floorUrl($e, '/rounds'), ['title' => 'Chairman'])->assertForbidden();
    $this->actingAs($stranger)->getJson(floorUrl($e))->assertNotFound();
});

it('keeps normal elections and floor elections apart', function () {
    [$owner, $floor] = makeMeeting(1);
    $normal = Event::create(['user_id' => $owner->id, 'name' => 'Union', 'link_token' => (string) \Illuminate\Support\Str::uuid()]);
    expect($normal->fresh()->mode)->toBe('standard');

    // Floor routes don't exist for a normal event, and the normal voting pages don't find a floor one.
    $this->actingAs($owner)->getJson(floorUrl($normal))->assertNotFound();
    $this->getJson("/api/public/floor/{$normal->link_token}")->assertNotFound();
    $this->getJson("/api/public/events/{$floor->link_token}")->assertNotFound();
    $this->postJson("/api/public/events/{$floor->link_token}/vote", ['code' => 'MEMBER01', 'choices' => [['category_id' => 1, 'candidate_id' => 1]]])->assertNotFound();
    $this->getJson("/api/public/events/{$floor->link_token}/results")->assertNotFound();

    // A floor election has no ballot of categories and candidates.
    $this->actingAs($owner)->postJson("/api/events/{$floor->id}/categories", ['name' => 'President'])->assertStatus(409);
    $this->actingAs($owner)->postJson("/api/events/{$floor->id}/reset-votes", ['confirm_name' => 'AGM 2026'])->assertStatus(409);

    // Its links and invitations point at the floor page.
    $this->actingAs($owner)->getJson("/api/events/{$floor->id}/voting-link")->assertJsonPath('public_url', rtrim(config('app.frontend_url'), '/') . "/floor/{$floor->link_token}");
    $this->actingAs($owner)->getJson("/api/events/{$normal->id}/voting-link")->assertJsonPath('public_url', rtrim(config('app.frontend_url'), '/') . "/vote/{$normal->link_token}");

    // Settings: a floor election ignores the normal-only ones; it is ended from the control screen.
    $this->actingAs($owner)->patchJson("/api/events/{$floor->id}", ['name' => 'AGM', 'ends_at' => now()->subHour()->toIso8601String(), 'results_visibility' => 'live'])
        ->assertOk()->assertJsonPath('name', 'AGM')->assertJsonPath('ends_at', null);

    // Duplicating copies the list of posts.
    $this->actingAs($owner)->postJson(floorUrl($floor, '/rounds'), ['title' => 'Chairman', 'vice_title' => 'Vice Chairman']);
    $copy = $this->actingAs($owner)->postJson("/api/events/{$floor->id}/duplicate")->assertCreated()->assertJsonPath('mode', 'floor')->json('id');
    expect(FloorRound::where('event_id', $copy)->value('vice_title'))->toBe('Vice Chairman');
});

it('counts every vote when a whole hall votes at once', function () {
    [$owner, $e] = makeMeeting(300);
    $r = openRound($owner, $e, 'Chairman', 'Vice Chairman', ['Ada', 'Bola', 'Chidi']);
    $ids = [nomineeId($r, 'Ada'), nomineeId($r, 'Bola'), nomineeId($r, 'Chidi')];
    foreach (range(1, 300) as $i) {
        floorVote($e, sprintf('MEMBER%02d', $i), $r, $ids[$i % 3])->assertOk();
    }
    expect(FloorRound::find($r)->ballots)->toBe(300)->and((int) DB::table('floor_nominees')->where('round_id', $r)->sum('votes'))->toBe(300);
});

it('takes nominations from members, one per code per post, and the organiser picks the ballot', function () {
    [$owner, $e] = makeMeeting(4);
    $token = $e->link_token;
    $this->actingAs($owner)->postJson(floorUrl($e, '/rounds'), ['title' => 'Chairman', 'vice_title' => 'Vice Chairman']);
    $r = FloorRound::first()->id;
    $nominate = fn (string $code, string $name) => $this->postJson("/api/public/floor/{$token}/nominate", ['code' => $code, 'round_id' => $r, 'name' => $name]);

    $nominate('MEMBER01', 'Ada Obi')->assertStatus(409); // not open yet
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/nominations"), ['open' => true])->assertOk()->assertJsonPath('rounds.0.nominations_open', true);
    $this->getJson("/api/public/floor/{$token}")->assertJsonPath('nominating.0.title', 'Chairman');

    $nominate('MEMBER01', 'Ada Obi')->assertOk();
    $nominate('MEMBER02', '  ada   obi ')->assertOk();
    $nominate('MEMBER03', 'Bola Ade')->assertOk();
    $nominate('MEMBER01', 'Chidi')->assertStatus(409); // one per code per post
    $nominate('WRONG999', 'Chidi')->assertStatus(422);

    $state = $this->actingAs($owner)->getJson(floorUrl($e))->assertOk();
    $state->assertJsonPath('rounds.0.nominations.0.count', 2)->assertJsonPath('rounds.0.nominations.1.name', 'Bola Ade');
    // Nothing links a nomination to the code that made it.
    expect(\Illuminate\Support\Facades\Schema::getColumnListing('floor_nominations'))->not->toContain('voter_id');
    $this->postJson("/api/public/floor/{$token}/code", ['code' => 'MEMBER01'])->assertJsonPath('nominated_round_ids', [$r]);

    // The organiser decides the ballot; starting the vote closes nominations.
    $this->actingAs($owner)->putJson(floorUrl($e, "/rounds/{$r}/nominees"), ['names' => ['Ada Obi', 'Bola Ade', 'Dayo']])->assertOk();
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/open"))->assertOk()->assertJsonPath('rounds.0.nominations_open', false);
    $nominate('MEMBER04', 'Eze')->assertStatus(409);
    $this->actingAs($owner)->postJson(floorUrl($e, "/rounds/{$r}/nominations"), ['open' => true])->assertStatus(409);
});

it('shows live counts while voting when the organiser turns them on', function () {
    [$owner, $e] = makeMeeting(3);
    $token = $e->link_token;
    $r = openRound($owner, $e, 'Chairman', 'Vice', ['Ada', 'Bola']);
    floorVote($e, 'MEMBER01', $r, nomineeId($r, 'Ada'))->assertOk();

    // Off (the default): nobody sees counts during the vote.
    $this->getJson("/api/public/floor/{$token}")->assertJsonPath('event.live_counts', false)
        ->assertJsonMissingPath('current_round.nominees.0.votes')->assertJsonPath('current_round.ballots', null);

    // Only the organiser's team can change it.
    $other = User::factory()->create();
    $this->actingAs($other)->postJson(floorUrl($e, '/settings'), ['live_counts' => true])->assertNotFound();

    $this->actingAs($owner)->postJson(floorUrl($e, '/settings'), ['live_counts' => true])->assertOk()
        ->assertJsonPath('event.floor_live_counts', true)->assertJsonPath('rounds.0.nominees.0.votes', 1);
    floorVote($e, 'MEMBER02', $r, nomineeId($r, 'Ada'))->assertOk();
    floorVote($e, 'MEMBER03', $r, nomineeId($r, 'Bola'))->assertOk();
    \Illuminate\Support\Facades\Cache::flush(); // the public state is cached for 2 seconds
    $this->getJson("/api/public/floor/{$token}")->assertJsonPath('event.live_counts', true)
        ->assertJsonPath('current_round.ballots', 3)
        ->assertJsonPath('current_round.nominees.0.votes', 2)->assertJsonPath('current_round.nominees.1.votes', 1);
    expect($e->auditLogs()->where('action', 'floor.settings')->count())->toBe(1);
});
