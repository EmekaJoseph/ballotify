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
