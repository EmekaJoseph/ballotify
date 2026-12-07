<?php

use App\Mail\AccountValidityNotice;
use App\Models\AccountLog;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function approveFor(User $admin, User $user, int $days)
{
    return test()->actingAs($admin)->postJson("/api/admin/users/{$user->id}/approval", ['approved' => true, 'days' => $days]);
}

it('needs a number of days to approve an account, and shows the days left', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $ada = User::factory()->awaitingApproval()->create();

    $this->actingAs($admin)->postJson("/api/admin/users/{$ada->id}/approval", ['approved' => true])
        ->assertStatus(422)->assertJsonValidationErrors('days');
    $this->actingAs($admin)->postJson("/api/admin/users/{$ada->id}/approval", ['approved' => true, 'days' => 0])
        ->assertStatus(422);

    approveFor($admin, $ada, 14)->assertOk()
        ->assertJsonPath('access_days_left', 14)->assertJsonPath('access_expired', false)
        ->assertJsonMissingPath('expiry_warned_at');
    expect($ada->fresh()->access_expires_at->diffInDays(now()->addDays(14), true))->toBeLessThan(0.01);

    $this->actingAs($ada->fresh())->getJson('/api/me')->assertJsonPath('access_days_left', 14);
    expect(AccountLog::where('action', 'admin.approved')->value('description'))->toContain('+14 days');
});

it('adds new days on top of the days left, or from today once expired', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $ada = User::factory()->create(['access_expires_at' => now()->addDays(5)]);

    $this->actingAs($admin)->postJson("/api/admin/users/{$ada->id}/validity", ['days' => 14])
        ->assertOk()->assertJsonPath('access_days_left', 19);

    $bola = User::factory()->create(['access_expires_at' => now()->subDays(10)]);
    $this->actingAs($admin)->postJson("/api/admin/users/{$bola->id}/validity", ['days' => 7])
        ->assertOk()->assertJsonPath('access_days_left', 7)->assertJsonPath('access_expired', false);
    expect(AccountLog::where('action', 'admin.validity')->where('user_id', $bola->id)->value('description'))->toStartWith('Account renewed');

    // Admin accounts never expire; only the admin can give days.
    $other = User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin)->postJson("/api/admin/users/{$other->id}/validity", ['days' => 7])->assertStatus(422);
    $this->actingAs($ada->fresh())->postJson("/api/admin/users/{$ada->id}/validity", ['days' => 7])->assertNotFound();
});

it('locks the owner’s dashboard the moment the days run out, but leaves their events alone', function () {
    $ada = User::factory()->create(['access_expires_at' => now()->addHour()]);
    $event = Event::create([
        'user_id' => $ada->id, 'name' => 'Church council', 'link_token' => (string) Str::uuid(),
        'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'results_visibility' => 'live',
    ]);
    $this->actingAs($ada)->getJson('/api/events')->assertOk();

    $this->travel(2)->hours();

    $this->actingAs($ada->fresh())->getJson('/api/events')
        ->assertForbidden()->assertJsonPath('account_expired', true);
    $this->actingAs($ada->fresh())->postJson('/api/events', ['name' => 'Another'])->assertForbidden();
    $this->actingAs($ada->fresh())->patchJson('/api/me', ['name' => 'New name'])->assertForbidden();
    // Still signed in: the dashboard can load the profile (to show the locked screen) and sign out.
    $this->actingAs($ada->fresh())->getJson('/api/me')->assertOk()
        ->assertJsonPath('access_expired', true)->assertJsonPath('access_days_left', 0);

    // The event and its public pages carry on.
    $this->getJson("/api/public/events/{$event->link_token}")->assertOk();
    $this->getJson("/api/public/events/{$event->link_token}/results")->assertOk();

    // Renewed: back in straight away.
    $admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin)->postJson("/api/admin/users/{$ada->id}/validity", ['days' => 7])->assertOk();
    $this->actingAs($ada->fresh())->getJson('/api/events')->assertOk();
});

it('lets an expired owner sign in to see the locked screen', function () {
    User::factory()->create(['email' => 'ada@example.com', 'password' => 'secret123', 'access_expires_at' => now()->subDay()]);

    $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'secret123'])
        ->assertOk()->assertJsonPath('user.access_expired', true);
});

it('never expires a platform admin', function () {
    $admin = User::factory()->create(['is_admin' => true, 'access_expires_at' => now()->subYear()]);

    $this->actingAs($admin)->getJson('/api/admin/overview')->assertOk();
    $this->actingAs($admin)->getJson('/api/me')->assertJsonPath('access_expired', false)->assertJsonPath('access_days_left', null);
});

it('emails the owner 3 days before the end and when it ends, once each', function () {
    Mail::fake();
    $ada = User::factory()->create(['access_expires_at' => now()->addDays(10)]);
    User::factory()->create(['is_admin' => true, 'access_expires_at' => now()->addDay()]); // never emailed

    $this->artisan('ballotify:account-expiry')->assertSuccessful();
    Mail::assertNothingSent();

    $this->travel(7)->days();
    $this->travel(1)->hours();
    $this->artisan('ballotify:account-expiry')->assertSuccessful();
    $this->artisan('ballotify:account-expiry')->assertSuccessful();
    Mail::assertSent(AccountValidityNotice::class, 1);
    Mail::assertSent(AccountValidityNotice::class, fn ($m) => $m->kind === 'soon' && $m->hasTo($ada->email));

    $this->travel(3)->days();
    $this->artisan('ballotify:account-expiry')->assertSuccessful();
    $this->artisan('ballotify:account-expiry')->assertSuccessful();
    Mail::assertSent(AccountValidityNotice::class, 2);
    Mail::assertSent(AccountValidityNotice::class, fn ($m) => $m->kind === 'expired' && $m->hasTo($ada->email));
    expect(AccountLog::where('action', 'account.expired')->where('user_id', $ada->id)->count())->toBe(1);

    // Renewing starts the emails afresh for the new period.
    $ada->fresh()->extendAccess(2);
    $this->artisan('ballotify:account-expiry')->assertSuccessful();
    Mail::assertSent(AccountValidityNotice::class, 3);
});

it('lists expired and expiring accounts for the admin', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    User::factory()->create(['email' => 'old@example.com', 'access_expires_at' => now()->subDay()]);
    User::factory()->create(['email' => 'soon@example.com', 'access_expires_at' => now()->addDays(2)]);
    User::factory()->create(['email' => 'fine@example.com', 'access_expires_at' => now()->addDays(30)]);

    $this->actingAs($admin)->getJson('/api/admin/users?filter=expired')->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('data.0.email', 'old@example.com');
    $this->actingAs($admin)->getJson('/api/admin/users?filter=expiring')->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('data.0.email', 'soon@example.com');
    $this->actingAs($admin)->getJson('/api/admin/overview')->assertJsonPath('expired_users', 1);
});

it('clears the validity when the approval is withdrawn', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $ada = User::factory()->create(['access_expires_at' => now()->addDays(9)]);

    $this->actingAs($admin)->postJson("/api/admin/users/{$ada->id}/approval", ['approved' => false])->assertOk()
        ->assertJsonPath('access_days_left', null);
    approveFor($admin, $ada->fresh(), 7)->assertOk()->assertJsonPath('access_days_left', 7);
});

it('renders both expiry emails', function () {
    $ada = User::factory()->create(['name' => 'Ada Obi', 'access_expires_at' => now()->addDays(2)]);
    $soon = (new AccountValidityNotice($ada, 'soon'))->render();
    expect($soon)->toContain('Ada Obi')->toContain('Valid until');
    expect((new AccountValidityNotice($ada, 'soon'))->envelope()->subject)->toContain('expires in 2 days');

    $ada->forceFill(['access_expires_at' => now()->subHour()])->save();
    $expired = (new AccountValidityNotice($ada->fresh(), 'expired'))->render();
    expect($expired)->toContain('Expired on')->not->toContain('Days left');
});
