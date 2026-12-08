<?php

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('asks for the owner\'s password before deleting an event', function () {
    $owner = User::factory()->create(); // password: "password"
    $event = Event::create(['user_id' => $owner->id, 'name' => 'AGM', 'link_token' => 'tok-del']);

    $this->actingAs($owner)->deleteJson("/api/events/{$event->id}")
        ->assertStatus(422)->assertJsonValidationErrors('password');
    $this->actingAs($owner)->deleteJson("/api/events/{$event->id}", ['password' => 'wrong-password'])
        ->assertStatus(422)->assertJsonPath('errors.password.0', 'That password is incorrect.');
    expect(Event::find($event->id))->not->toBeNull();

    $this->actingAs($owner)->deleteJson("/api/events/{$event->id}", ['password' => 'password'])->assertOk();
    expect(Event::find($event->id))->toBeNull();
});

it('still refuses someone who doesn\'t own the event, even with their own password', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $event = Event::create(['user_id' => $owner->id, 'name' => 'AGM', 'link_token' => 'tok-del-2']);

    $this->actingAs($other)->deleteJson("/api/events/{$event->id}", ['password' => 'password'])->assertNotFound();
    expect(Event::find($event->id))->not->toBeNull();
});

it('keeps a deleted event in the bin, where only the platform admin can restore it', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);
    $event = Event::create(['user_id' => $owner->id, 'name' => 'AGM', 'link_token' => 'tok-bin']);

    $this->actingAs($owner)->deleteJson("/api/events/{$event->id}", ['password' => 'password'])->assertOk();

    // Gone for the owner and for voters…
    $this->actingAs($owner)->getJson("/api/events/{$event->id}")->assertNotFound();
    $this->actingAs($owner)->getJson('/api/events')->assertJsonCount(0);
    $this->getJson('/api/public/events/tok-bin')->assertNotFound();
    // …and the owner can't reach the bin.
    $this->actingAs($owner)->getJson('/api/admin/deleted-events')->assertNotFound(); // the admin area doesn't reveal itself
    $this->actingAs($owner)->postJson("/api/admin/deleted-events/{$event->id}/restore")->assertNotFound();

    // The admin sees it, with the date it goes for good, and restores it.
    $this->actingAs($admin)->getJson('/api/admin/deleted-events')->assertOk()
        ->assertJsonPath('data.0.name', 'AGM')->assertJsonPath('data.0.user.email', $owner->email)
        ->assertJsonStructure(['data' => [['purge_at', 'deleted_at', 'voters_count']]]);
    $this->actingAs($admin)->postJson("/api/admin/deleted-events/{$event->id}/restore")->assertOk();
    $this->actingAs($owner)->getJson("/api/events/{$event->id}")->assertOk();
    $this->actingAs($admin)->postJson("/api/admin/deleted-events/{$event->id}/restore")->assertNotFound(); // not in the bin any more
});

it('removes binned events for good after 30 days, or at once by the admin with their password', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);
    $old = Event::create(['user_id' => $owner->id, 'name' => 'Old', 'link_token' => 'tok-old']);
    $recent = Event::create(['user_id' => $owner->id, 'name' => 'Recent', 'link_token' => 'tok-recent']);
    $now = Event::create(['user_id' => $owner->id, 'name' => 'Now', 'link_token' => 'tok-now']);
    $old->delete();
    $this->travel(20)->days();
    $recent->delete();
    $now->delete();
    $this->travel(11)->days();

    $this->artisan('ballotify:purge-deleted-events')->assertSuccessful();
    expect(Event::withTrashed()->find($old->id))->toBeNull()
        ->and(Event::withTrashed()->find($recent->id))->not->toBeNull();

    $this->actingAs($admin)->deleteJson("/api/admin/deleted-events/{$now->id}", ['password' => 'nope'])->assertStatus(422);
    $this->actingAs($admin)->deleteJson("/api/admin/deleted-events/{$now->id}", ['password' => 'password'])->assertOk();
    expect(Event::withTrashed()->find($now->id))->toBeNull();
    // Only events in the bin can be removed this way.
    $live = Event::create(['user_id' => $owner->id, 'name' => 'Live', 'link_token' => 'tok-live']);
    $this->actingAs($admin)->deleteJson("/api/admin/deleted-events/{$live->id}", ['password' => 'password'])->assertNotFound();
});

it('turns off two-step login from the server when the phone and recovery codes are lost', function () {
    $user = User::factory()->create();
    $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_recovery_codes' => [], 'two_factor_confirmed_at' => now()])->save();
    expect($user->fresh()->two_factor_enabled)->toBeTrue();

    $this->artisan('ballotify:two-factor-off', ['email' => strtoupper($user->email)])
        ->expectsConfirmation("Turn off two-step login for {$user->email}?", 'yes')->assertSuccessful();
    expect($user->fresh()->two_factor_enabled)->toBeFalse();
    $this->artisan('ballotify:two-factor-off', ['email' => 'nobody@example.com'])->assertFailed();
});
