<?php

use App\Actions\GameNightAttendance;
use App\Actions\InviteToGameNight;
use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\GameNightSeries;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use App\Notifications\GameNightInvited;
use App\Notifications\WaitlistSeatOffered;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 12:00:00');
    RateLimiter::clear('game-night-invitations:1');
});

function invitedGuest(GameNight $night, RsvpStatus $status = RsvpStatus::Invited): GameNightInvitation
{
    $membership = GroupMembership::factory()->for($night->group)->accepted()->create();
    $factory = GameNightInvitation::factory()->for($night)->for($membership->user);

    return match ($status) {
        RsvpStatus::Going => $factory->going()->create(),
        RsvpStatus::Waitlisted => $factory->waitlisted()->create(),
        RsvpStatus::Offered => $factory->offered()->create(),
        default => $factory->create(['status' => $status]),
    };
}

test('hosts can invite all accepted group members without reserving guest seats', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $pending = GroupMembership::factory()->for($night->group)->create();

    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night])
        ->call('invite')->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_invitations', ['game_night_id' => $night->id, 'user_id' => $member->user_id, 'status' => 'invited']);
    $this->assertDatabaseMissing('game_night_invitations', ['user_id' => $pending->user_id]);
    $this->assertDatabaseMissing('game_night_invitations', ['user_id' => $night->host_id]);
    Notification::assertSentTo($member->user, GameNightInvited::class);
    Notification::assertCount(1);
});

test('a member hosting an event can invite the group owner', function () {
    Notification::fake();
    $member = GroupMembership::factory()->accepted()->create();
    $night = GameNight::factory()->for($member->group)->for($member->user, 'host')->create();

    app(InviteToGameNight::class)->send($night, $member->user, 'group', 'single');

    $this->assertDatabaseHas('game_night_invitations', ['game_night_id' => $night->id, 'user_id' => $member->group->owner_id]);
    Notification::assertSentTo($member->group->owner, GameNightInvited::class);
});

test('hosts can invite a single member and repeated sends do not duplicate invitations', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    GroupMembership::factory()->for($night->group)->accepted()->create();
    $invitations = app(InviteToGameNight::class);

    $invitations->send($night, $night->host, (string) $member->user_id, 'single');
    $invitations->send($night, $night->host, (string) $member->user_id, 'single');

    $this->assertDatabaseCount('game_night_invitations', 1);
    Notification::assertSentToTimes($member->user, GameNightInvited::class, 1);
});

test('series invites send one email per person and skip past and canceled dates', function () {
    Notification::fake();
    $night = GameNight::factory()->for(GameNightSeries::factory(), 'series')->create();
    $later = GameNight::factory()->for($night->group)->for($night->host, 'host')->for($night->series, 'series')
        ->create(['scheduled_date' => '2027-02-20']);
    GameNight::factory()->for($night->group)->for($night->series, 'series')->canceled()->create(['scheduled_date' => '2027-03-20']);
    GameNight::factory()->for($night->group)->for($night->series, 'series')
        ->create(['scheduled_date' => '2026-11-20', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subMonth()->addHours(4)]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night])
        ->set('inviteScope', 'series')->call('invite')->assertHasNoErrors();

    $this->assertDatabaseCount('game_night_invitations', 2);
    $this->assertDatabaseHas('game_night_invitations', ['game_night_id' => $later->id, 'user_id' => $member->user_id]);
    Notification::assertSentTo($member->user, GameNightInvited::class, fn (GameNightInvited $notification): bool => count($notification->invitationIds) === 2);
    Notification::assertCount(1);
});

test('invalid recipients or scopes do not send invitations', function (string $field, string $value) {
    Notification::fake();
    $night = GameNight::factory()->create();
    GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night])
        ->set($field, $value)->call('invite')->assertHasErrors([$field]);

    $this->assertDatabaseCount('game_night_invitations', 0);
    Notification::assertNothingSent();
})->with([
    'outsider' => ['inviteRecipient', '9999'],
    'invalid recipient' => ['inviteRecipient', 'bad'],
    'invalid scope' => ['inviteScope', 'all'],
    'series on standalone' => ['inviteScope', 'series'],
]);

test('event invitations are rate limited', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    GroupMembership::factory()->for($night->group)->accepted()->create();
    RateLimiter::increment('game-night-invitations:'.$night->host_id, 60, 10);

    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night])
        ->call('invite')->assertHasErrors(['inviteRecipient'])->assertSee('Please wait a minute');

    Notification::assertNothingSent();
    RateLimiter::clear('game-night-invitations:'.$night->host_id);
});

test('the last seat is assigned once even when guests use stale event objects', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $first = invitedGuest($night);
    $second = invitedGuest($night);
    $attendance = app(GameNightAttendance::class);
    $staleNight = $night->fresh();

    $attendance->respond($night, $first->user, 'attend');
    $attendance->respond($staleNight, $second->user, 'attend');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $first->id, 'status' => 'going']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $second->id, 'status' => 'waitlisted', 'waitlisted_at' => now()]);
    Notification::assertNothingSent();
});

test('repeat RSVPs preserve waitlist order and do not create duplicate rows', function () {
    $night = GameNight::factory()->create(['capacity' => 1]);
    $guest = invitedGuest($night);
    $attendance = app(GameNightAttendance::class);
    $attendance->respond($night, $guest->user, 'attend');
    $this->travel(1)->hours();

    $attendance->respond($night, $guest->user, 'attend');

    $this->assertDatabaseCount('game_night_invitations', 1);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $guest->id, 'waitlisted_at' => '2026-12-10 12:00:00']);
});

test('a dropout offers a held seat to the first waiter and accepting confirms attendance', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $going = invitedGuest($night, RsvpStatus::Going);
    $first = invitedGuest($night, RsvpStatus::Waitlisted);
    $second = invitedGuest($night, RsvpStatus::Waitlisted);
    $attendance = app(GameNightAttendance::class);

    $attendance->respond($night, $going->user, 'decline');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $first->id, 'status' => 'offered', 'offer_expires_at' => '2026-12-11 12:00:00']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $second->id, 'status' => 'waitlisted']);
    Notification::assertSentTo($first->user, WaitlistSeatOffered::class);
    Livewire::actingAs($first->user)->test('game-night-attendance', ['gameNight' => $night])
        ->assertSee('Accept seat')->call('respond', 'accept')->assertHasNoErrors()->assertSee('Your RSVP: Going');
    $this->assertDatabaseHas('game_night_invitations', ['id' => $first->id, 'status' => 'going', 'offer_expires_at' => null]);
});

test('declining a held offer immediately offers the next guest without duplicate emails on refresh', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $offered = invitedGuest($night, RsvpStatus::Offered);
    $next = invitedGuest($night, RsvpStatus::Waitlisted);
    $attendance = app(GameNightAttendance::class);

    $attendance->respond($night, $offered->user, 'decline');
    $attendance->reconcile($night);
    $attendance->reconcile($night);

    $this->assertDatabaseHas('game_night_invitations', ['id' => $offered->id, 'status' => 'declined']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $next->id, 'status' => 'offered']);
    Notification::assertSentToTimes($next->user, WaitlistSeatOffered::class, 1);
});

test('new RSVPs cannot take a seat held for a waitlist offer', function () {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $offered = invitedGuest($night, RsvpStatus::Offered);
    $newGuest = invitedGuest($night);

    app(GameNightAttendance::class)->respond($night, $newGuest->user, 'attend');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $newGuest->id, 'status' => 'waitlisted']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $offered->id, 'status' => 'offered']);
});

test('the scheduled command expires offers and moves to the next waiter', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $expired = invitedGuest($night, RsvpStatus::Offered);
    $next = invitedGuest($night, RsvpStatus::Waitlisted);
    $this->travel(24)->hours();

    $this->artisan('game-nights:process-waitlists')->assertSuccessful();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $expired->id, 'status' => 'expired', 'offer_token' => null]);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $next->id, 'status' => 'offered']);
    Notification::assertSentTo($next->user, WaitlistSeatOffered::class);
});

test('accepting an expired offer cannot reclaim a seat already offered to the next guest', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $expired = invitedGuest($night, RsvpStatus::Offered);
    $next = invitedGuest($night, RsvpStatus::Waitlisted);
    $this->travel(24)->hours();

    $status = app(GameNightAttendance::class)->respond($night, $expired->user, 'accept');

    expect($status)->toBe(RsvpStatus::Expired);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $expired->id, 'status' => 'expired']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $next->id, 'status' => 'offered']);
});

test('expired guests may rejoin at the back of the waitlist', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $expired = invitedGuest($night, RsvpStatus::Offered);
    invitedGuest($night, RsvpStatus::Waitlisted);
    $waiting = invitedGuest($night, RsvpStatus::Waitlisted);
    $this->travel(24)->hours();

    app(GameNightAttendance::class)->respond($night, $expired->user, 'attend');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $expired->id, 'status' => 'waitlisted', 'waitlisted_at' => now()]);
    Livewire::actingAs($expired->user)->test('game-night-attendance', ['gameNight' => $night])->assertSee('You are number 2 on the waitlist.');
});

test('seat offer deadlines never extend beyond the event start', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2, 'starts_at' => now()->addHours(3), 'ends_at' => now()->addHours(7)]);
    $waiting = invitedGuest($night, RsvpStatus::Waitlisted);

    app(GameNightAttendance::class)->reconcile($night);

    $this->assertDatabaseHas('game_night_invitations', ['id' => $waiting->id, 'status' => 'offered', 'offer_expires_at' => '2026-12-10 15:00:00']);
});

test('capacity increases offer additional seats to waiting guests', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 1]);
    $first = invitedGuest($night, RsvpStatus::Waitlisted);
    $second = invitedGuest($night, RsvpStatus::Waitlisted);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.capacity', 3)->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $first->id, 'status' => 'offered']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $second->id, 'status' => 'offered']);
    Notification::assertSentTimes(WaitlistSeatOffered::class, 2);
});

test('capacity cannot shrink below confirmed guests or outstanding offers', function (RsvpStatus $status) {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $guest = invitedGuest($night, $status);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.capacity', 1)->call('save')->assertHasErrors(['form.capacity']);

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'capacity' => 2]);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $guest->id, 'status' => $status->value]);
})->with([RsvpStatus::Going, RsvpStatus::Offered]);

test('canceling a date invalidates its offers and sends no more seat offers', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $offered = invitedGuest($night, RsvpStatus::Offered);
    $next = invitedGuest($night, RsvpStatus::Waitlisted);

    Livewire::actingAs($night->host)->test('pages::game-nights.show', ['gameNight' => $night])->call('cancel')->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $offered->id, 'status' => 'expired']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $next->id, 'status' => 'waitlisted']);
    Notification::assertSentTimes(WaitlistSeatOffered::class, 0);
});

test('uninvited members and hosts cannot RSVP', function (string $role) {
    $night = GameNight::factory()->create();
    $user = $role === 'host' ? $night->host : GroupMembership::factory()->for($night->group)->accepted()->create()->user;

    Livewire::actingAs($user)->test('game-night-attendance', ['gameNight' => $night])->call('respond', 'attend')->assertForbidden();

    $this->assertDatabaseCount('game_night_invitations', 0);
})->with(['host', 'uninvited']);

test('members cannot send or revoke invitations for another hosts event', function (string $action) {
    Notification::fake();
    $night = GameNight::factory()->create();
    $guest = invitedGuest($night);

    Livewire::actingAs($guest->user)->test('game-night-attendance', ['gameNight' => $night])
        ->call($action, ...($action === 'revoke' ? [$guest->id] : []))->assertForbidden();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $guest->id, 'status' => 'invited']);
    Notification::assertNothingSent();
})->with(['invite', 'revoke']);

test('hosts cannot revoke invitations belonging to another event', function () {
    $night = GameNight::factory()->create();
    $otherGuest = invitedGuest(GameNight::factory()->create());

    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night])
        ->call('revoke', $otherGuest->id)->assertNotFound();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $otherGuest->id, 'status' => 'invited']);
});

test('revoking a confirmed guest passes the seat to the next waiter', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $going = invitedGuest($night, RsvpStatus::Going);
    $waiting = invitedGuest($night, RsvpStatus::Waitlisted);

    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night])
        ->call('revoke', $going->id)->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $going->id, 'status' => 'revoked']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $waiting->id, 'status' => 'offered']);
    expect(Gate::forUser($going->user)->allows('respond', $night))->toBeFalse();
});

test('leaving the group revokes upcoming RSVPs and frees seats immediately', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $going = invitedGuest($night, RsvpStatus::Going);
    $waiting = invitedGuest($night, RsvpStatus::Waitlisted);

    Livewire::actingAs($going->user)->test('pages::groups.show', ['group' => $night->group])->call('leaveGroup')->assertRedirect();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $going->id, 'status' => 'revoked']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $waiting->id, 'status' => 'offered']);
    Notification::assertSentTo($waiting->user, WaitlistSeatOffered::class);
});

test('past canceled or revoked invitations cannot RSVP', function (string $state) {
    $night = GameNight::factory()->create();
    $guest = invitedGuest($night, $state === 'revoked' ? RsvpStatus::Revoked : RsvpStatus::Invited);
    if ($state === 'past') {
        $night->update(['starts_at' => now()->subHour()]);
    } elseif ($state === 'canceled') {
        $night->update(['canceled_at' => now()]);
    }

    Livewire::actingAs($guest->user)->test('game-night-attendance', ['gameNight' => $night])
        ->call('respond', 'attend')->assertForbidden();

    $this->assertDatabaseMissing('game_night_invitations', ['id' => $guest->id, 'status' => 'going']);
})->with(['past', 'canceled', 'revoked']);

test('invalid RSVP actions cannot change attendance', function () {
    $night = GameNight::factory()->create();
    $guest = invitedGuest($night);

    Livewire::actingAs($guest->user)->test('game-night-attendance', ['gameNight' => $night])
        ->call('respond', 'whatever')->assertHasErrors(['rsvp']);

    $this->assertDatabaseHas('game_night_invitations', ['id' => $guest->id, 'status' => 'invited']);
});

test('outdated offer emails are skipped after expiry acceptance revocation or token change', function (string $state) {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $guest = invitedGuest($night, RsvpStatus::Offered);
    $notification = new WaitlistSeatOffered($guest->id, $guest->offer_token);
    match ($state) {
        'expired' => $this->travel(24)->hours(),
        'accepted' => $guest->update(['status' => RsvpStatus::Going]),
        'revoked' => $guest->update(['status' => RsvpStatus::Revoked]),
        'new offer' => $guest->update(['offer_token' => 'new-token']),
        'canceled' => $night->update(['canceled_at' => now()]),
    };

    expect($notification->shouldSend($guest->user, 'mail'))->toBeFalse();
})->with(['expired', 'accepted', 'revoked', 'new offer', 'canceled']);

test('outdated invitation emails are skipped when dates are canceled or answered', function () {
    $night = GameNight::factory()->create();
    $guest = invitedGuest($night);
    $notification = new GameNightInvited([$guest->id]);
    $guest->update(['status' => RsvpStatus::Declined]);

    expect($notification->shouldSend($guest->user, 'mail'))->toBeFalse();
});

test('invitation and offer emails escape event titles and host names', function () {
    $night = GameNight::factory()->create(['title' => '<script>title()</script>']);
    $night->host->update(['name' => '<script>host()</script>']);
    $guest = invitedGuest($night);
    $invitation = (new GameNightInvited([$guest->id]))->toMail($guest->user)->render();
    $guest->update(['status' => RsvpStatus::Offered, 'offer_expires_at' => now()->addDay()]);
    $offer = (new WaitlistSeatOffered($guest->id, 'token'))->toMail($guest->user)->render();

    expect((string) $invitation)->toContain('&lt;script&gt;')->not->toContain('<script>');
    expect((string) $offer)->toContain('&lt;script&gt;')->not->toContain('<script>');
});

test('a guest can decline an invitation then RSVP later without a second invitation', function () {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $guest = invitedGuest($night);
    $attendance = app(GameNightAttendance::class);
    $attendance->respond($night, $guest->user, 'decline');

    Livewire::actingAs($guest->user)->test('game-night-attendance', ['gameNight' => $night])
        ->assertSee('Your RSVP: Not going')->call('respond', 'attend')->assertHasNoErrors()->assertSee('Your RSVP: Going');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $guest->id, 'status' => 'going']);
});

test('leaving a waitlist does not affect confirmed guests', function () {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $going = invitedGuest($night, RsvpStatus::Going);
    $waiting = invitedGuest($night, RsvpStatus::Waitlisted);

    app(GameNightAttendance::class)->respond($night, $waiting->user, 'decline');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $going->id, 'status' => 'going']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $waiting->id, 'status' => 'declined', 'waitlisted_at' => null]);
});

test('removing a group member invalidates their held offer and advances the queue', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $offered = invitedGuest($night, RsvpStatus::Offered);
    $waiting = invitedGuest($night, RsvpStatus::Waitlisted);
    $membership = $night->group->memberships()->where('user_id', $offered->user_id)->sole();

    Livewire::actingAs($night->host)->test('pages::groups.show', ['group' => $night->group])
        ->call('removeMember', $membership->id)->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $offered->id, 'status' => 'revoked']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $waiting->id, 'status' => 'offered']);
    Notification::assertSentTo($waiting->user, WaitlistSeatOffered::class);
});

test('hosts can reinvite someone whose invitation was revoked', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    $guest = invitedGuest($night, RsvpStatus::Revoked);

    app(InviteToGameNight::class)->send($night, $night->host, (string) $guest->user_id, 'single');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $guest->id, 'status' => 'invited']);
    Notification::assertSentTo($guest->user, GameNightInvited::class);
});

test('shortening a game night start date also shortens outstanding offer deadlines', function () {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $offered = invitedGuest($night, RsvpStatus::Offered);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.date', '2026-12-10')->set('form.startTime', '08:00')->set('form.endTime', '10:00')->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_invitations', ['id' => $offered->id, 'offer_expires_at' => '2026-12-10 14:00:00']);
});

test('future capacity changes roll back if a later occurrence already has too many guests', function () {
    $first = GameNight::factory()->for(GameNightSeries::factory(), 'series')->create(['capacity' => 3]);
    $later = GameNight::factory()->for($first->group)->for($first->host, 'host')->for($first->series, 'series')
        ->create(['scheduled_date' => '2027-02-20', 'capacity' => 3]);
    invitedGuest($later, RsvpStatus::Going);

    Livewire::actingAs($first->host)->test('pages::game-nights.edit', ['gameNight' => $first])
        ->set('scope', 'future')->set('form.capacity', 1)->call('save')->assertHasErrors(['form.capacity']);

    $this->assertDatabaseHas('game_nights', ['id' => $first->id, 'capacity' => 3]);
    $this->assertDatabaseHas('game_nights', ['id' => $later->id, 'capacity' => 3]);
});

test('uninvited outsiders cannot view the attendance component or its invitations', function () {
    $night = GameNight::factory()->create();
    invitedGuest($night);

    Livewire::actingAs(User::factory()->create())->test('game-night-attendance', ['gameNight' => $night])->assertNotFound();
});

test('queued invitation and offer emails are skipped for former group members', function () {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $guest = invitedGuest($night);
    $inviteMail = new GameNightInvited([$guest->id]);
    $guest->update(['status' => RsvpStatus::Offered, 'offer_token' => 'token', 'offer_expires_at' => now()->addDay()]);
    $offerMail = new WaitlistSeatOffered($guest->id, 'token');
    $night->group->memberships()->where('user_id', $guest->user_id)->delete();

    expect($inviteMail->shouldSend($guest->user, 'mail'))->toBeFalse();
    expect($offerMail->shouldSend($guest->user, 'mail'))->toBeFalse();
});

test('accepting the same offer twice does not reserve an additional seat', function () {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $guest = invitedGuest($night, RsvpStatus::Offered);
    $attendance = app(GameNightAttendance::class);
    $attendance->respond($night, $guest->user, 'accept');

    $attendance->respond($night, $guest->user, 'accept');

    $this->assertDatabaseCount('game_night_invitations', 1);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $guest->id, 'status' => 'going']);
    expect($night->reservedSeats())->toBe(2);
});

test('waitlist priority follows RSVP order even within the same second', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['capacity' => 2]);
    $going = invitedGuest($night, RsvpStatus::Going);
    $earlyInvitation = invitedGuest($night);
    $laterInvitation = invitedGuest($night);
    $attendance = app(GameNightAttendance::class);
    $attendance->respond($night, $laterInvitation->user, 'attend');
    $attendance->respond($night, $earlyInvitation->user, 'attend');

    $attendance->respond($night, $going->user, 'decline');

    $this->assertDatabaseHas('game_night_invitations', ['id' => $laterInvitation->id, 'status' => 'offered']);
    $this->assertDatabaseHas('game_night_invitations', ['id' => $earlyInvitation->id, 'status' => 'waitlisted']);
    Notification::assertSentTo($laterInvitation->user, WaitlistSeatOffered::class);
});

test('leaving and immediately rejoining the queue moves a guest behind current waiters', function () {
    $night = GameNight::factory()->create(['capacity' => 1]);
    $first = invitedGuest($night);
    $second = invitedGuest($night);
    $attendance = app(GameNightAttendance::class);
    $attendance->respond($night, $first->user, 'attend');
    $attendance->respond($night, $second->user, 'attend');
    $attendance->respond($night, $first->user, 'decline');

    $attendance->respond($night, $first->user, 'attend');

    Livewire::actingAs($first->user)->test('game-night-attendance', ['gameNight' => $night])->assertSee('You are number 2 on the waitlist.');
});
