<?php

use App\Actions\BrowseGameNights;
use App\Actions\GameNightAttendance;
use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use App\Notifications\GameNightChanged;
use App\Notifications\WaitlistSeatOffered;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
});

test('existing default nights remain invite only for an accepted member', function () {
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($member->user)->test('game-night-attendance', ['gameNight' => $night])->assertSee('Ask the host for an invitation')->call('respond', 'attend')->assertForbidden();

    expect($night->fresh()->open_to_group)->toBeFalse();
    $this->assertDatabaseCount('game_night_invitations', 0);
});

test('accepted members can RSVP directly and repeat clicks do not take extra seats or send invitations', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['open_to_group' => true, 'capacity' => 2]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    $page = Livewire::actingAs($member->user)->test('game-night-attendance', ['gameNight' => $night])->assertSee('You can RSVP without a separate invitation')
        ->call('respond', 'attend')->assertHasNoErrors()->assertSee('Your seat is reserved')->call('respond', 'attend')->assertHasNoErrors();

    expect($night->reservedSeats())->toBe(2);
    $this->assertDatabaseCount('game_night_invitations', 1);
    $this->assertDatabaseHas('game_night_invitations', ['game_night_id' => $night->id, 'user_id' => $member->user_id, 'status' => 'going']);
    Notification::assertNothingSent();
});

test('accepting a group invitation grants access to existing open nights without reserving any seats', function () {
    $night = GameNight::factory()->create(['open_to_group' => true]);
    $second = GameNight::factory()->for($night->group)->create(['open_to_group' => true]);
    $membership = GroupMembership::factory()->for($night->group)->create();

    Livewire::actingAs($membership->user)->test('pages::groups.index')->call('acceptInvitation', $membership->id)->assertHasNoErrors();
    $this->assertDatabaseCount('game_night_invitations', 0);
    expect(Gate::forUser($membership->user)->allows('respond', $second))->toBeTrue();
    Livewire::test('game-night-attendance', ['gameNight' => $night])->call('respond', 'attend')->assertHasNoErrors();
    expect($second->reservedSeats())->toBe(1);
});

test('direct RSVPs allocate the last seat before adding the next player to the waitlist', function () {
    $night = GameNight::factory()->create(['open_to_group' => true, 'capacity' => 2]);
    $first = GroupMembership::factory()->for($night->group)->accepted()->create();
    $second = GroupMembership::factory()->for($night->group)->accepted()->create();
    $attendance = app(GameNightAttendance::class);

    expect($attendance->respond($night, $first->user, 'attend'))->toBe(RsvpStatus::Going);
    expect($attendance->respond($night, $second->user, 'attend'))->toBe(RsvpStatus::Waitlisted);

    expect($night->reservedSeats())->toBe(2);
    $this->assertDatabaseHas('game_night_invitations', ['user_id' => $second->user_id, 'status' => 'waitlisted', 'queue_position' => 1]);
});

test('direct RSVPs respect held seat offers', function () {
    $night = GameNight::factory()->create(['open_to_group' => true, 'capacity' => 2]);
    $held = GroupMembership::factory()->for($night->group)->accepted()->create();
    GameNightInvitation::factory()->for($night)->for($held->user)->offered()->create();
    $new = GroupMembership::factory()->for($night->group)->accepted()->create();

    expect(app(GameNightAttendance::class)->respond($night, $new->user, 'attend'))->toBe(RsvpStatus::Waitlisted);

    expect($night->reservedSeats())->toBe(2);
});

test('new group members join behind the existing waitlist and cannot jump ahead when a seat opens', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['open_to_group' => true, 'capacity' => 2]);
    $going = GroupMembership::factory()->for($night->group)->accepted()->create();
    GameNightInvitation::factory()->for($night)->for($going->user)->going()->create();
    $waiting = GroupMembership::factory()->for($night->group)->accepted()->create();
    $first = GameNightInvitation::factory()->for($night)->for($waiting->user)->waitlisted()->create(['queue_position' => 1]);
    $new = GroupMembership::factory()->for($night->group)->accepted()->create();
    $attendance = app(GameNightAttendance::class);

    $attendance->respond($night, $new->user, 'attend');
    $attendance->respond($night, $going->user, 'decline');

    expect($first->fresh()->status)->toBe(RsvpStatus::Offered);
    $this->assertDatabaseHas('game_night_invitations', ['user_id' => $new->user_id, 'status' => 'waitlisted', 'queue_position' => 2]);
    Notification::assertSentTo($waiting->user, WaitlistSeatOffered::class);
});

test('open nights still reject outsiders pending members and removed members', function (string $membershipState) {
    $night = GameNight::factory()->create(['open_to_group' => true]);
    $user = User::factory()->create();
    if ($membershipState !== 'outsider') {
        $membership = GroupMembership::factory()->for($night->group)->for($user)->create(['accepted_at' => $membershipState === 'removed' ? now() : null]);
        if ($membershipState === 'removed') {
            $membership->delete();
        }
    }

    Livewire::actingAs($user)->test('game-night-attendance', ['gameNight' => $night])->assertNotFound();

    expect(Gate::forUser($user)->allows('respond', $night))->toBeFalse();
    $this->assertDatabaseCount('game_night_invitations', 0);
})->with(['outsider', 'pending', 'removed']);

test('revoked players cannot rejoin directly even when a night is open', function () {
    $night = GameNight::factory()->create(['open_to_group' => true]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $invitation = GameNightInvitation::factory()->for($night)->for($member->user)->create(['status' => RsvpStatus::Revoked]);

    Livewire::actingAs($member->user)->test('game-night-attendance', ['gameNight' => $night])->assertSee('Your invitation was revoked')->call('respond', 'attend')->assertForbidden();

    expect($invitation->fresh()->status)->toBe(RsvpStatus::Revoked);
});

test('canceled started and host RSVPs cannot create a new attendance record on an open night', function (string $state) {
    $night = GameNight::factory()->create(['open_to_group' => true, ...match ($state) {
        'canceled' => ['canceled_at' => now()],
        'started' => ['starts_at' => now()->subHour()],
        default => [],
    }]);
    $user = $state === 'host' ? $night->host : GroupMembership::factory()->for($night->group)->accepted()->create()->user;

    Livewire::actingAs($user)->test('game-night-attendance', ['gameNight' => $night])->call('respond', 'attend')->assertForbidden();

    $this->assertDatabaseCount('game_night_invitations', 0);
})->with(['canceled', 'started', 'host']);

test('a stale open page cannot RSVP after the host switches back to invite only', function () {
    $night = GameNight::factory()->create(['open_to_group' => true]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $page = Livewire::actingAs($member->user)->test('game-night-attendance', ['gameNight' => $night]);
    $night->update(['open_to_group' => false]);

    $page->call('respond', 'attend')->assertForbidden();

    $this->assertDatabaseCount('game_night_invitations', 0);
});

test('closing group RSVPs preserves existing confirmations while blocking members without a response', function () {
    Notification::fake();
    $night = GameNight::factory()->create(['open_to_group' => true]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    app(GameNightAttendance::class)->respond($night, $member->user, 'attend');
    $new = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])->assertSet('form.openToGroup', true)->set('form.openToGroup', false)->call('save')->assertHasNoErrors();

    expect($night->fresh()->open_to_group)->toBeFalse();
    expect(Gate::forUser($new->user)->allows('respond', $night->fresh()))->toBeFalse();
    expect(Gate::forUser($member->user)->allows('respond', $night->fresh()))->toBeTrue();
    $this->assertDatabaseHas('game_night_invitations', ['user_id' => $member->user_id, 'status' => 'going']);
    Notification::assertSentTo($member->user, GameNightChanged::class);
});

test('hosts can opt a repeating schedule into group RSVPs and edit future dates while preserving exceptions', function () {
    $group = Group::factory()->create();
    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])->set('form.title', 'Monthly games')->set('form.location', 'Home')
        ->set('form.date', '2027-01-16')->set('form.frequency', 'monthly')->set('form.repeatUntil', '2027-03-20')->set('form.openToGroup', true)->call('save')->assertHasNoErrors();
    $nights = GameNight::query()->orderBy('starts_at')->get();
    expect($nights->pluck('open_to_group')->all())->toBe([true, true, true]);
    $nights[2]->update(['is_exception' => true]);

    Livewire::test('pages::game-nights.edit', ['gameNight' => $nights[1]])->set('scope', 'future')->set('form.openToGroup', false)->call('save')->assertHasNoErrors();

    expect(GameNight::query()->orderBy('starts_at')->pluck('open_to_group')->all())->toBe([true, false, true]);
});

test('open nights appear as available to RSVP in discovery without creating invitations', function () {
    $night = GameNight::factory()->create(['open_to_group' => true]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($member->user)->test('pages::game-nights.index')->assertSee('Open to group')->assertSee('RSVP to this night');

    $browse = app(BrowseGameNights::class);
    expect($browse->summary($browse->query($member->user, '')->findOrFail($night->id), $member->user)['rsvp'])->toBe('Can RSVP');
    $this->assertDatabaseCount('game_night_invitations', 0);
});

test('hosts can open an existing invite only night for a newly accepted member', function () {
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->assertSet('form.openToGroup', false)->set('form.openToGroup', true)->call('save')->assertHasNoErrors();
    Livewire::actingAs($member->user)->test('game-night-attendance', ['gameNight' => $night])
        ->call('respond', 'attend')->assertHasNoErrors();

    expect($night->fresh()->open_to_group)->toBeTrue();
    $this->assertDatabaseHas('game_night_invitations', ['game_night_id' => $night->id, 'user_id' => $member->user_id, 'status' => 'going']);
});

test('a member can decline an open night then reserve a seat later', function () {
    $night = GameNight::factory()->create(['open_to_group' => true]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $attendance = app(GameNightAttendance::class);

    expect($attendance->respond($night, $member->user, 'decline'))->toBe(RsvpStatus::Declined);
    expect($night->reservedSeats())->toBe(1);
    expect($attendance->respond($night, $member->user, 'attend'))->toBe(RsvpStatus::Going);
    expect($night->reservedSeats())->toBe(2);
    $this->assertDatabaseCount('game_night_invitations', 1);
});
