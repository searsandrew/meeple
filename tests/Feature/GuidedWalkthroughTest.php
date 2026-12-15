<?php

use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use Livewire\Livewire;

test('registration queues the walkthrough without replacing the normal redirect', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'New Player', 'email' => 'player@example.test',
        'password' => 'password', 'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));
    $this->assertDatabaseHas('users', ['email' => 'player@example.test', 'onboarding_step' => 0, 'onboarding_track' => null]);
});

test('existing accounts are not interrupted and can restart the guide from the account menu', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Getting started');

    Livewire::test('guided-walkthrough')->assertSet('show', false)
        ->dispatch('start-walkthrough')->assertSet('show', true)->assertSee('How are you getting started?');

    $this->assertDatabaseHas('users', ['id' => $user->id, 'onboarding_step' => 0]);
});

test('new players get invitation guidance and their progress resumes after a reload', function () {
    $user = User::factory()->create(['onboarding_step' => 0]);
    Livewire::actingAs($user)->test('guided-walkthrough')->assertSet('show', true)
        ->call('choose', 'player')->assertSee('Start with your group invitation.')->call('next')->assertSee('Pick your night. Reserve your seat.');

    Livewire::test('guided-walkthrough')->assertSet('show', true)->assertSee('Pick your night. Reserve your seat.');
    $this->assertDatabaseHas('users', ['id' => $user->id, 'onboarding_step' => 2, 'onboarding_track' => 'player']);
});

test('hosts get group creation and group open RSVP guidance', function () {
    $user = User::factory()->create(['onboarding_step' => 0]);

    Livewire::actingAs($user)->test('guided-walkthrough')->call('choose', 'host')->assertSee('First, gather your group.')
        ->call('next')->assertSee('Put a date on the calendar.')->assertSee('Choose who can RSVP')
        ->call('next')->assertSee('Let’s make a group')->call('finish', 'groups')->assertRedirect(route('groups.index'));

    $this->assertDatabaseHas('users', ['id' => $user->id, 'onboarding_step' => null, 'onboarding_track' => null]);
});

test('back and next stay within the tour and returning to the beginning allows choosing another path', function () {
    $user = User::factory()->create(['onboarding_step' => 0]);
    $tour = Livewire::actingAs($user)->test('guided-walkthrough')->call('previous')->call('next');
    expect($user->fresh()->onboarding_step)->toBe(0);

    $tour->call('choose', 'host')->call('previous')->call('choose', 'player')->call('next')->call('next')->call('next');
    $this->assertDatabaseHas('users', ['id' => $user->id, 'onboarding_step' => 3, 'onboarding_track' => 'player']);
});

test('skip or closing the guide dismisses it persistently without advancing another account', function () {
    $user = User::factory()->create(['onboarding_step' => 2, 'onboarding_track' => 'host']);
    $other = User::factory()->create(['onboarding_step' => 1, 'onboarding_track' => 'player']);

    Livewire::actingAs($user)->test('guided-walkthrough')->call('dismiss')->assertSet('show', false)->call('next');
    Livewire::test('guided-walkthrough')->assertSet('show', false);

    $this->assertDatabaseHas('users', ['id' => $user->id, 'onboarding_step' => null, 'onboarding_track' => null]);
    $this->assertDatabaseHas('users', ['id' => $other->id, 'onboarding_step' => 1, 'onboarding_track' => 'player']);
});

test('invalid tour paths are rejected without changing saved progress', function () {
    $user = User::factory()->create(['onboarding_step' => 0]);

    Livewire::actingAs($user)->test('guided-walkthrough')->call('choose', 'admin')->assertHasErrors(['track']);

    $this->assertDatabaseHas('users', ['id' => $user->id, 'onboarding_step' => 0, 'onboarding_track' => null]);
});

test('tour completion can only redirect to known application destinations', function () {
    $user = User::factory()->create(['onboarding_step' => 3]);

    Livewire::actingAs($user)->test('guided-walkthrough')->call('finish', 'https://example.test')->assertRedirect(route('dashboard'));

    $this->assertDatabaseHas('users', ['id' => $user->id, 'onboarding_step' => null]);
});

test('guests cannot mount the authenticated walkthrough', function () {
    Livewire::test('guided-walkthrough')->assertForbidden();
});

test('invited players see their joined group and can open a night without reserving a seat', function () {
    $this->freezeTime();
    $member = GroupMembership::factory()->accepted()->create();
    $member->user->forceFill(['onboarding_step' => 1, 'onboarding_track' => 'player'])->save();
    $night = GameNight::factory()->for($member->group)->create(['open_to_group' => true]);

    Livewire::actingAs($member->user)->test('guided-walkthrough')
        ->assertSee('You’re part of '.$member->group->name.'.')->assertSee('Your membership is active')
        ->call('next')->assertSee('A waitlist place is not a reserved seat.')
        ->call('next')->assertSee($night->title)->call('openNight', $night->id)
        ->assertRedirect(route('game-nights.show', $night));

    expect($member->user->fresh()->onboarding_step)->toBeNull();
    $this->assertDatabaseCount('game_night_invitations', 0);
});

test('the joined group context takes priority and players can switch between their accepted groups', function () {
    $user = User::factory()->create(['onboarding_step' => 1, 'onboarding_track' => 'player']);
    $first = GroupMembership::factory()->for($user)->accepted()->for(Group::factory()->state(['name' => 'Alpha group']))->create()->group;
    $joined = GroupMembership::factory()->for($user)->accepted()->for(Group::factory()->state(['name' => 'Joined group']))->create()->group;
    $this->withSession(['onboarding_group' => $joined->public_code]);

    Livewire::actingAs($user)->test('guided-walkthrough')->assertSet('groupCode', $joined->public_code)
        ->assertSee('You’re part of Joined group.')
        ->set('groupCode', $first->public_code)->assertSee('You’re part of Alpha group.');

    Livewire::test('guided-walkthrough')->assertSet('groupCode', $first->public_code)
        ->call('finish', 'group')->assertRedirect(route('groups.show', $first));
});

test('the player guide only suggests upcoming dates they can respond to in their selected group', function () {
    $this->freezeTime();
    $member = GroupMembership::factory()->accepted()->create();
    $member->user->forceFill(['onboarding_step' => 3, 'onboarding_track' => 'player'])->save();
    $open = GameNight::factory()->for($member->group)->create(['title' => 'Open table', 'open_to_group' => true]);
    $invited = GameNight::factory()->for($member->group)->create(['title' => 'Invited table']);
    GameNightInvitation::factory()->for($invited)->for($member->user)->create();
    GameNight::factory()->for($member->group)->create(['title' => 'Not invited table']);
    GameNight::factory()->for($member->group)->canceled()->create(['title' => 'Canceled table', 'open_to_group' => true]);
    GameNight::factory()->for($member->group)->create(['title' => 'Past table', 'open_to_group' => true, 'starts_at' => now()->subDay()]);
    $revoked = GameNight::factory()->for($member->group)->create(['title' => 'Revoked table', 'open_to_group' => true]);
    GameNightInvitation::factory()->for($revoked)->for($member->user)->create(['status' => RsvpStatus::Revoked]);
    GameNight::factory()->create(['title' => 'Other group secret', 'open_to_group' => true]);

    Livewire::actingAs($member->user)->test('guided-walkthrough')->assertSee($open->title)->assertSee($invited->title)
        ->assertDontSee('Not invited table')->assertDontSee('Canceled table')->assertDontSee('Past table')
        ->assertDontSee('Revoked table')->assertDontSee('Other group secret');
});

test('the guide explains existing seat and waitlist responses', function (RsvpStatus $status, string $message) {
    $this->freezeTime();
    $member = GroupMembership::factory()->accepted()->create();
    $member->user->forceFill(['onboarding_step' => 3, 'onboarding_track' => 'player'])->save();
    $night = GameNight::factory()->for($member->group)->create();
    GameNightInvitation::factory()->for($night)->for($member->user)->create(['status' => $status, 'offer_expires_at' => $status === RsvpStatus::Offered ? now()->addHours(24) : null]);

    Livewire::actingAs($member->user)->test('guided-walkthrough')->assertSee($message);
})->with([
    'reserved' => [RsvpStatus::Going, 'Your seat is already reserved.'],
    'waiting' => [RsvpStatus::Waitlisted, 'You’re on the waitlist.'],
    'offered' => [RsvpStatus::Offered, 'A seat is held for you.'],
]);

test('the host path uses owned groups and directs them to schedule their next night', function () {
    $user = User::factory()->create(['onboarding_step' => 0]);
    $owned = Group::factory()->for($user, 'owner')->create();
    $member = GroupMembership::factory()->for($user)->accepted()->create();

    Livewire::actingAs($user)->test('guided-walkthrough')->call('choose', 'host')
        ->assertSet('groupCode', $owned->public_code)->assertSee('Open group &amp; add players', false)
        ->set('groupCode', $member->group->public_code)->assertSet('groupCode', $owned->public_code)
        ->call('next')->call('next')->assertSee('Plan a game night')
        ->call('finish', 'plan')->assertRedirect(route('game-nights.create', $owned));
});

test('forged or stale group context cannot expose another group or complete an unauthorized night action', function (string $state) {
    $this->freezeTime();
    $member = GroupMembership::factory()->accepted()->create();
    $member->user->forceFill(['onboarding_step' => 3, 'onboarding_track' => 'player'])->save();
    $night = GameNight::factory()->for($state === 'foreign' ? Group::factory()->create() : $member->group)->create(['title' => 'Unavailable night', 'open_to_group' => true]);
    $tour = Livewire::actingAs($member->user)->test('guided-walkthrough');
    if ($state === 'removed') {
        $member->delete();
    } elseif ($state === 'canceled') {
        $night->update(['canceled_at' => now()]);
    } elseif ($state === 'past') {
        $night->update(['starts_at' => now()->subSecond()]);
    }

    $tour->call('openNight', $night->id)->assertNotFound();

    expect($member->user->fresh()->onboarding_step)->toBe(3);
    $this->assertDatabaseCount('game_night_invitations', 0);
})->with(['foreign', 'removed', 'canceled', 'past']);

test('unknown group codes fall back to an authorized group and pending invitations are not memberships', function () {
    $user = User::factory()->create(['onboarding_step' => 1, 'onboarding_track' => 'player']);
    $pending = GroupMembership::factory()->for($user)->create();
    $this->withSession(['onboarding_group' => $pending->group->public_code]);

    Livewire::actingAs($user)->test('guided-walkthrough')->assertSet('groupCode', '')
        ->assertSee('Start with your group invitation.')->assertDontSee($pending->group->name)
        ->set('groupCode', 'INVALID')->assertSet('groupCode', '')
        ->call('next')->call('next')->assertSee('No nights to RSVP to yet')
        ->call('finish', 'group')->assertRedirect(route('groups.index'));
});
