<?php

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
