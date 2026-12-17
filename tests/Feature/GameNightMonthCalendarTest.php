<?php

use App\Models\Game;
use App\Models\GameNight;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
});

function calendarNight(array $attributes = [], ?User $owner = null): GameNight
{
    $group = Group::factory()->for($owner ?? User::factory()->create(), 'owner')->create();

    return GameNight::factory()->for($group)->create(array_replace(['starts_at' => '2027-01-16 23:00:00', 'ends_at' => '2027-01-17 03:00:00'], $attributes));
}

function calendarInvitation(GameNight $night, RsvpStatus $status, ?User $user = null, array $attributes = []): User
{
    $user ??= User::factory()->create();
    GroupMembership::factory()->for($night->group)->for($user)->accepted()->create();
    $night->invitations()->create(array_replace(['user_id' => $user->id, 'status' => $status], $attributes));

    return $user;
}

test('month view includes every visible night with titles groups times seats and personal status', function () {
    $night = calendarNight(['title' => 'Monthly games', 'capacity' => 6]);
    calendarInvitation($night, RsvpStatus::Going);
    calendarInvitation($night, RsvpStatus::Offered, attributes: ['offer_expires_at' => now()->addHours(12)]);
    $viewer = calendarInvitation($night, RsvpStatus::Invited);
    $later = calendarNight(['title' => 'Second night', 'starts_at' => '2027-01-16 23:30:00'], $night->host);
    GroupMembership::factory()->for($later->group)->for($viewer)->accepted()->create();

    $page = Livewire::actingAs($viewer)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('January 2027')
        ->assertSee('Monthly games')->assertSee('Second night')->assertSee('5:00 PM')->assertSee($night->group->name)->assertSee('3 seats available')->assertSee('You: Invited')->assertSee('You: Not invited');

    expect($page->instance()->eventsByDay->get('2027-01-16')->modelKeys())->toBe([$night->id, $later->id]);
    expect($page->instance()->summaries[$night->id]['availableSeats'])->toBe(3);
});

test('calendar fetches only the displayed weeks including adjacent month dates', function () {
    $owner = User::factory()->create();
    $dates = ['2026-12-26 18:00:00', '2026-12-27 06:00:00', '2027-01-16 18:00:00', '2027-02-07 05:59:00', '2027-02-07 06:00:00'];
    $nights = collect($dates)->map(fn (string $date) => calendarNight(['starts_at' => $date, 'ends_at' => CarbonImmutable::parse($date)->addHours(4)], $owner));

    $page = Livewire::actingAs($owner)->test('pages::game-nights.index')->set('displayMonth', '2027-01');

    expect($page->instance()->monthEvents->modelKeys())->toBe($nights->slice(1, 3)->pluck('id')->all());
    expect($page->instance()->calendarDays[0]->toDateString())->toBe('2026-12-27');
    expect(collect($page->instance()->calendarDays)->last()->toDateString())->toBe('2027-02-06');
    expect($page->instance()->gameNights->getCollection()->modelKeys())->toBe([$nights[2]->id]);
});

test('month navigation crosses years clears day selection and supports leap years', function () {
    $user = User::factory()->create();
    $page = Livewire::actingAs($user)->test('pages::game-nights.index')->assertSet('displayMonth', '2026-12')
        ->set('selectedDate', '2026-12-20')->call('nextMonth')->assertSet('displayMonth', '2027-01')->assertSet('selectedDate', null)->assertSet('upcoming', false)
        ->call('previousMonth')->assertSet('displayMonth', '2026-12')->set('displayMonth', '2028-02');

    expect(collect($page->instance()->calendarDays)->contains(fn ($day) => $day->toDateString() === '2028-02-29'))->toBeTrue();
    expect(count($page->instance()->calendarDays) % 7)->toBe(0);
    $page->call('currentMonth')->assertSet('displayMonth', '2026-12');
});

test('group filters apply to both calendar and list without exposing inaccessible groups', function () {
    $owner = User::factory()->create();
    $first = calendarNight(['title' => 'First group'], $owner);
    $second = calendarNight(['title' => 'Second group'], $owner);
    $private = calendarNight(['title' => 'Secret group night']);
    $pending = GroupMembership::factory()->for($owner)->create();
    GameNight::factory()->for($pending->group)->create(['title' => 'Pending group night', 'starts_at' => '2027-01-16 18:00:00']);

    $page = Livewire::actingAs($owner)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertDontSee('Secret group night')->assertDontSee('Pending group night')
        ->set('groupFilter', (string) $first->group_id)->assertSee('First group')->assertDontSee('Second group')
        ->set('groupFilter', (string) $private->group_id)->assertDontSee('Secret group night');
    expect($page->instance()->monthEvents)->toBeEmpty();
    expect($page->instance()->gameNights->total())->toBe(0);
    $page->set('groupFilter', '')->assertSee('First group')->assertSee('Second group');
});

test('accepted group members can see the calendar and lose access after removal', function () {
    $night = calendarNight(['title' => 'Membership protected']);
    $membership = GroupMembership::factory()->for($night->group)->accepted()->create();
    $page = Livewire::actingAs($membership->user)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('Membership protected');
    $membership->delete();

    $page->call('refreshCalendar')->assertDontSee('Membership protected');
    expect($page->instance()->groups)->toBeEmpty();
});

test('events move to the correct date and month in the chosen timezone', function () {
    $night = calendarNight(['starts_at' => '2027-01-01 00:30:00', 'ends_at' => '2027-01-01 04:00:00']);
    $page = Livewire::actingAs($night->host)->test('pages::game-nights.index')->set('displayMonth', '2027-01');
    expect($page->instance()->eventsByDay->get('2026-12-31')->modelKeys())->toBe([$night->id]);
    expect($page->instance()->gameNights->total())->toBe(0);

    $page->set('calendarTimezone', 'UTC');
    expect($page->instance()->eventsByDay->get('2027-01-01')->modelKeys())->toBe([$night->id]);
    expect($page->instance()->gameNights->getCollection()->modelKeys())->toBe([$night->id]);
});

test('selected days use local DST boundaries rather than fixed 24 hour windows', function (string $date, array $times) {
    $owner = User::factory()->create();
    $nights = collect($times)->map(fn (string $time) => calendarNight(['starts_at' => $time, 'ends_at' => CarbonImmutable::parse($time)->addHour()], $owner));

    $page = Livewire::actingAs($owner)->test('pages::game-nights.index')->set('selectedDate', $date);

    expect($page->instance()->gameNights->getCollection()->modelKeys())->toBe($nights->slice(1, 2)->pluck('id')->all());
})->with([
    'spring forward' => ['2027-03-14', ['2027-03-14 05:59:00', '2027-03-14 06:00:00', '2027-03-15 04:59:00', '2027-03-15 05:00:00']],
    'fall back' => ['2027-11-07', ['2027-11-07 04:59:00', '2027-11-07 05:00:00', '2027-11-08 05:59:00', '2027-11-08 06:00:00']],
]);

test('seat counts reserve the host going players and offers but exclude other RSVP states', function () {
    $night = calendarNight(['capacity' => 12]);
    foreach (RsvpStatus::cases() as $status) {
        calendarInvitation($night, $status);
    }
    $page = Livewire::actingAs($night->host)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('9 seats available')->assertSee('You: Hosting');

    expect($page->instance()->summaries[$night->id]['availableSeats'])->toBe(9);
});

test('a full night has no open seats and does not show negative availability', function () {
    $night = calendarNight(['capacity' => 1]);
    $page = Livewire::actingAs($night->host)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('Full')->assertDontSee('0 seats available');

    expect($page->instance()->summaries[$night->id]['availableSeats'])->toBe(0);
});

test('each personal RSVP status appears for the current player only', function (RsvpStatus $status) {
    $night = calendarNight();
    $viewer = calendarInvitation($night, $status, attributes: ['offer_expires_at' => now()->addHours(12)]);
    calendarInvitation($night, RsvpStatus::Going);

    Livewire::actingAs($viewer)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('You: '.$status->label());
})->with(RsvpStatus::cases());

test('an expired seat offer is not presented as still available to accept', function (bool $hasDeadline) {
    $night = calendarNight();
    $viewer = calendarInvitation($night, RsvpStatus::Offered, attributes: ['offer_expires_at' => $hasDeadline ? now()->subSecond() : null]);

    Livewire::actingAs($viewer)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('You: Offer expired')->assertDontSee('You: Seat offered');
})->with([true, false]);

test('canceled started and ended nights show their state instead of seats available', function (string $state) {
    $attributes = match ($state) {
        'canceled' => ['canceled_at' => now()],
        'started' => ['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()],
        'ended' => ['starts_at' => now()->subHours(3), 'ends_at' => now()->subHour()],
    };
    $night = calendarNight($attributes);
    $page = Livewire::actingAs($night->host)->test('pages::game-nights.index')->set('displayMonth', $night->starts_at->timezone('America/Chicago')->format('Y-m'));

    expect($page->instance()->summaries[$night->id]['availability'])->toBe(ucfirst($state));
})->with(['canceled', 'started', 'ended']);

test('refresh updates seat counts and status without clearing calendar filters', function () {
    $night = calendarNight(['capacity' => 2]);
    $viewer = calendarInvitation($night, RsvpStatus::Invited);
    $page = Livewire::actingAs($viewer)->test('pages::game-nights.index')->set('selectedDate', '2027-01-16')->set('groupFilter', (string) $night->group_id)->assertSee('1 seat available');
    $night->invitations()->where('user_id', $viewer->id)->update(['status' => RsvpStatus::Going]);

    $page->call('refreshCalendar')->assertSet('selectedDate', '2027-01-16')->assertSet('groupFilter', (string) $night->group_id)->assertSee('Full')->assertSee('You: Going');
});

test('the upcoming list remains accessible after viewing a past month', function () {
    $night = calendarNight(['title' => 'Future night']);
    $page = Livewire::actingAs($night->host)->test('pages::game-nights.index')->set('displayMonth', '2025-01')->call('clearDate')->assertSet('upcoming', true)->assertSee('Future night');

    expect($page->instance()->gameNights->getCollection()->modelKeys())->toBe([$night->id]);
});

test('invalid months and dates show validation errors and preserve a usable calendar', function (string $field, string $value) {
    Livewire::actingAs(User::factory()->create())->test('pages::game-nights.index')->set($field, $value)->assertHasErrors($field)->assertSee('Game nights')->call('currentMonth')->assertSet('displayMonth', '2026-12');
})->with([
    ['displayMonth', 'not-a-month'], ['displayMonth', '2027-13'], ['displayMonth', ''], ['displayMonth', '1899-12'], ['displayMonth', '2200-01'], ['selectedDate', '2027-02-29'],
]);

test('calendar titles and group names remain escaped', function () {
    $night = calendarNight(['title' => '<script>night()</script>']);
    $night->group->update(['name' => '<script>group()</script>']);

    Livewire::actingAs($night->host)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('&lt;script&gt;night()', false)->assertDontSee('<script>night()</script>', false)->assertDontSee('<script>group()</script>', false);
});

test('clearing the optional day filter leaves a usable month list', function () {
    $night = calendarNight();
    $page = Livewire::actingAs($night->host)->test('pages::game-nights.index')->set('selectedDate', '2027-01-16')->set('selectedDate', '')->assertHasNoErrors()->assertSet('selectedDate', null);

    expect($page->instance()->gameNights->getCollection()->modelKeys())->toBe([$night->id]);
});

test('a canceled nights seat offer is never shown as actionable', function () {
    $night = calendarNight(['canceled_at' => now()]);
    $viewer = calendarInvitation($night, RsvpStatus::Offered, attributes: ['offer_expires_at' => now()->addHours(12)]);

    Livewire::actingAs($viewer)->test('pages::game-nights.index')->set('displayMonth', '2027-01')->assertSee('Canceled')->assertSee('You: Offer expired')->assertDontSee('You: Seat offered');
});

test('agenda directs actionable invitations to review and other nights to details', function (string $state, bool $canReply) {
    $night = calendarNight($state === 'canceled' ? ['canceled_at' => now()] : []);
    $viewer = calendarInvitation($night, match ($state) {
        'invited', 'canceled' => RsvpStatus::Invited,
        'offered', 'expired' => RsvpStatus::Offered,
        default => RsvpStatus::Going,
    }, attributes: ['offer_expires_at' => $state === 'expired' ? now()->subMinute() : now()->addHours(12)]);

    $page = Livewire::actingAs($viewer)->test('pages::game-nights.index');

    $page->assertSeeHtml('href="'.route('game-nights.show', $night).'"');
    if ($canReply) {
        $page->assertSee('Review invitation');
    } else {
        $page->assertDontSee('Review invitation')->assertSee('View game night');
    }
})->with([
    'invited' => ['invited', true],
    'seat offered' => ['offered', true],
    'expired offer' => ['expired', false],
    'canceled event' => ['canceled', false],
    'already going' => ['going', false],
]);

test('agenda includes escaped locations and keeps the selected group when clearing a day', function () {
    $night = calendarNight(['location' => '<script>location()</script>']);
    $page = Livewire::actingAs($night->host)->test('pages::game-nights.index')
        ->set('groupFilter', (string) $night->group_id)->set('selectedDate', '2027-01-16');

    $page->call('showMonth')->assertSet('selectedDate', null)->assertSet('groupFilter', (string) $night->group_id)
        ->assertSee('&lt;script&gt;location()', false)->assertDontSee('<script>location()</script>', false);
});

test('agenda cards show confirmed attendee photos and at most three planned games', function () {
    $night = calendarNight(['games' => "Cascadia\nWingspan\nAgricola\nHidden fourth game"]);
    $game = Game::factory()->create(['name' => 'Cascadia', 'thumbnail_url' => 'https://example.test/cascadia.jpg']);
    $night->selectedGames()->attach($game);
    $going = calendarInvitation($night, RsvpStatus::Going, User::factory()->create(['name' => 'Confirmed Player']));
    calendarInvitation($night, RsvpStatus::Offered, User::factory()->create(['name' => 'Offered Player']));
    calendarInvitation($night, RsvpStatus::Waitlisted, User::factory()->create(['name' => 'Waitlisted Player']));

    Livewire::actingAs($night->host)->test('pages::game-nights.index')
        ->assertSee('Who’s coming')
        ->assertSee($going->name)
        ->assertDontSee('Offered Player')
        ->assertDontSee('Waitlisted Player')
        ->assertSee('https://example.test/cascadia.jpg', false)
        ->assertSee('No box art available for Wingspan')
        ->assertSee('Cascadia')->assertSee('Wingspan')->assertSee('Agricola')
        ->assertDontSee('Hidden fourth game')->assertSee('+1 more');
});
