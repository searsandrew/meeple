<?php

use App\Actions\GameNightAttendance;
use App\Models\GameNight;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    Cache::flush();
});

function experienceGuest(GameNight $night, RsvpStatus $status = RsvpStatus::Invited): User
{
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $night->invitations()->create(['user_id' => $member->user_id, 'status' => $status, 'queue_position' => $status === RsvpStatus::Waitlisted ? 1 : null,
        'offer_expires_at' => $status === RsvpStatus::Offered ? now()->addHours(12) : null]);

    return $member->user;
}

test('upcoming nights prioritize the plan and hide score entry until play starts', function () {
    $night = GameNight::factory()->create();
    $guest = experienceGuest($night);

    Livewire::actingAs($guest)->test('pages::game-nights.show', ['gameNight' => $night])->assertSet('activeTab', 'plan')
        ->assertSee('The plan')->assertSee('Discussion')->assertSee('Food & snacks')->assertDontSee('Digital scorecards')->assertDontSee('Host controls');
});

test('started nights open on scores and plays with closed RSVPs', function () {
    $night = GameNight::factory()->create(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    $guest = experienceGuest($night, RsvpStatus::Going);

    Livewire::actingAs($guest)->test('pages::game-nights.show', ['gameNight' => $night])->assertSet('activeTab', 'results')->assertSee('Digital scorecards')->assertSee('Games played')->assertSee('RSVPs are closed');
});

test('only the event host gets management controls even when a group owner attends', function () {
    $memberHost = GroupMembership::factory()->accepted()->create();
    $night = GameNight::factory()->for($memberHost->group)->for($memberHost->user, 'host')->create();
    $guest = experienceGuest($night);

    $this->actingAs($memberHost->user)->get(route('game-nights.show', $night))->assertOk()->assertSee('Host controls')->assertSee('Edit game night')->assertSee('Invite your group');
    $this->actingAs($guest)->get(route('game-nights.show', $night))->assertOk()->assertDontSee('Host controls')->assertDontSee('Invite your group')->assertDontSee('Cancel selected dates');
    $this->actingAs($night->group->owner)->get(route('game-nights.show', $night))->assertOk()->assertDontSee('Host controls')->assertDontSee('Edit game night');
});

test('RSVP panel contains the player actions without management controls', function () {
    $night = GameNight::factory()->create();
    $guest = experienceGuest($night);

    Livewire::actingAs($guest)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'rsvp'])->assertSee('Your spot at the table')->assertSee('Reserve my seat')
        ->assertDontSee('Invite your group')->assertDontSee('Manage invitations')->call('respond', 'attend')->assertHasNoErrors()->assertSee('Your RSVP: Going')->assertSee('Your seat is reserved');
    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'rsvp'])->assertDontSee('Send invitations')->assertSee('You’re hosting')->assertSee('Manage this night');
});

test('a full table offers the waitlist as the primary action and then shows position', function () {
    $night = GameNight::factory()->create(['capacity' => 1]);
    $guest = experienceGuest($night);

    Livewire::actingAs($guest)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'rsvp'])->assertSee('Join waitlist')->assertDontSee('Reserve my seat')
        ->call('respond', 'attend')->assertHasNoErrors()->assertSee('Waitlist #1')->assertSee('Leave waitlist');
});

test('an offered seat shows a deadline and explicit acceptance actions', function () {
    $night = GameNight::factory()->create(['capacity' => 2]);
    $guest = experienceGuest($night, RsvpStatus::Offered);

    Livewire::actingAs($guest)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'rsvp'])->assertSee('Accept by')->assertSee('Accept seat')->assertSee('Decline seat')
        ->assertDontSee('Reserve my seat')->call('respond', 'accept')->assertHasNoErrors()->assertSee('Your RSVP: Going')->assertDontSee('Accept seat');
});

test('revoked and uninvited members receive an explanation without RSVP actions', function (bool $revoked) {
    $night = GameNight::factory()->create();
    $guest = $revoked ? experienceGuest($night, RsvpStatus::Revoked) : GroupMembership::factory()->for($night->group)->accepted()->create()->user;

    Livewire::actingAs($guest)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'rsvp'])->assertDontSee('Reserve my seat')->assertDontSee('Join waitlist')
        ->assertSee($revoked ? 'Your invitation was revoked' : 'Ask the host for an invitation');
})->with([true, false]);

test('management panels reject nonhosts and invalid panel names', function () {
    $night = GameNight::factory()->create();
    $guest = experienceGuest($night);

    Livewire::actingAs($guest)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'manage'])->assertForbidden();
    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'unknown'])->assertNotFound();
});

test('invitation changes notify the other attendance panel and refresh current data', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    $guest = GroupMembership::factory()->for($night->group)->accepted()->create()->user;
    $primary = Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'rsvp']);

    $management = Livewire::test('game-night-attendance', ['gameNight' => $night, 'panel' => 'manage'])->assertDontSee('Your spot at the table')
        ->call('invite')->assertHasNoErrors()->assertDispatched('game-night-attendance-updated')->assertSee($guest->name);
    app(GameNightAttendance::class)->respond($night, $guest, 'attend');
    $primary->dispatch('game-night-attendance-updated');

    expect($primary->instance()->gameNight->invitations->sole()->status)->toBe(RsvpStatus::Going);
    $management->call('revoke', $night->invitations()->sole()->id)->assertDispatched('game-night-attendance-updated');
    $primary->dispatch('game-night-attendance-updated');
    expect($primary->instance()->gameNight->invitations->sole()->status)->toBe(RsvpStatus::Revoked);
});

test('cancellation closes RSVP and removes active host controls', function () {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.show', ['gameNight' => $night])->call('cancel')->assertHasNoErrors()->assertSee('This date is canceled')->assertDontSee('Edit game night');
    Livewire::test('game-night-attendance', ['gameNight' => $night->fresh(), 'panel' => 'rsvp'])->assertSee('RSVPs are closed')->assertDontSee('Reserve my seat')->assertDontSee('Accept seat');
});
