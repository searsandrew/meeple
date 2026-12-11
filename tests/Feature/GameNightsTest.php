<?php

use App\Models\GameNight;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-09 12:00:00');
});

function gameNightInput(array $overrides = []): array
{
    return array_replace([
        'title' => 'Saturday games',
        'description' => 'Bring your favorite game.',
        'location' => 'The game room',
        'games' => "Cascadia\nWingspan",
        'capacity' => 6,
        'date' => '2027-01-16',
        'startTime' => '18:00',
        'endTime' => '22:00',
        'endsNextDay' => false,
        'timezone' => 'America/Chicago',
        'frequency' => 'none',
        'repeatUntil' => '',
    ], $overrides);
}

function createGameNightSchedule(Group $group, array $overrides = []): void
{
    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form', gameNightInput($overrides))->call('save')->assertHasNoErrors();
}

test('game night pages require sign in and verification', function () {
    $gameNight = GameNight::factory()->create();

    $this->get(route('game-nights.index'))->assertRedirect(route('login'));
    $this->get(route('game-nights.create', $gameNight->group))->assertRedirect(route('login'));
    $this->get(route('game-nights.show', $gameNight))->assertRedirect(route('login'));
    $this->get(route('game-nights.edit', $gameNight))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('game-nights.index'))->assertRedirect(route('verification.notice'));
});

test('hosts can create a one off game night with their seat reserved', function () {
    $group = Group::factory()->create();

    createGameNightSchedule($group);

    $this->assertDatabaseHas('game_nights', [
        'group_id' => $group->id, 'host_id' => $group->owner_id, 'series_id' => null,
        'title' => 'Saturday games', 'location' => 'The game room', 'capacity' => 6,
        'starts_at' => '2027-01-17 00:00:00', 'ends_at' => '2027-01-17 04:00:00', 'timezone' => 'America/Chicago',
    ]);
    $this->assertDatabaseCount('game_night_series', 0);
    $this->get(route('game-nights.show', GameNight::query()->sole()))->assertOk()
        ->assertSee('Your seat is already reserved.')->assertSee('5 seats open')->assertSee('6:00 PM');
});

test('accepted group members can host their own nights', function () {
    $membership = GroupMembership::factory()->accepted()->create();

    Livewire::actingAs($membership->user)->test('pages::game-nights.create', ['group' => $membership->group])
        ->set('form', gameNightInput())->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('game_nights', ['host_id' => $membership->user_id, 'group_id' => $membership->group_id]);
});

test('third saturday schedules include every month of the year', function () {
    $group = Group::factory()->create();

    createGameNightSchedule($group, ['frequency' => 'monthly', 'repeatUntil' => '2027-12-31']);

    expect(GameNight::query()->orderBy('scheduled_date')->get()->map(fn (GameNight $night) => $night->starts_at->setTimezone($night->timezone)->toDateString())->all())
        ->toBe(['2027-01-16', '2027-02-20', '2027-03-20', '2027-04-17', '2027-05-15', '2027-06-19', '2027-07-17', '2027-08-21', '2027-09-18', '2027-10-16', '2027-11-20', '2027-12-18']);
    $this->assertDatabaseHas('game_night_series', ['frequency' => 'monthly', 'weekday' => 6, 'week_of_month' => 3, 'repeat_until' => '2027-12-31']);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-03-20', 'starts_at' => '2027-03-20 23:00:00']);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-11-20', 'starts_at' => '2027-11-21 00:00:00']);
});

test('monthly schedules skip missing fifth weekdays without drifting', function () {
    $group = Group::factory()->create();

    createGameNightSchedule($group, ['date' => '2027-01-30', 'frequency' => 'monthly', 'repeatUntil' => '2027-05-31']);

    expect(GameNight::query()->orderBy('scheduled_date')->get()->map(fn (GameNight $night) => $night->scheduled_date)->all())
        ->toBe(['2027-01-30', '2027-05-29']);
});

test('weekly schedules cross year boundaries and include the last date', function () {
    $group = Group::factory()->create();

    createGameNightSchedule($group, ['date' => '2026-12-26', 'frequency' => 'weekly', 'repeatUntil' => '2027-01-09']);

    expect(GameNight::query()->orderBy('scheduled_date')->get()->map(fn (GameNight $night) => $night->scheduled_date)->all())
        ->toBe(['2026-12-26', '2027-01-02', '2027-01-09']);
});

test('hosts can preview dates before saving the schedule', function () {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form', gameNightInput(['frequency' => 'monthly', 'repeatUntil' => '2027-03-20']))
        ->call('preview')->assertHasNoErrors()->assertSet('previewDates', ['2027-01-16', '2027-02-20', '2027-03-20']);

    $this->assertDatabaseCount('game_nights', 0);
});

test('overnight events end on the following local day', function () {
    $group = Group::factory()->create();

    createGameNightSchedule($group, ['startTime' => '22:00', 'endTime' => '02:00', 'endsNextDay' => true]);

    $this->assertDatabaseHas('game_nights', ['starts_at' => '2027-01-17 04:00:00', 'ends_at' => '2027-01-17 08:00:00']);
});

test('invalid game night details are rejected without creating events', function (string $field, mixed $value, string $message) {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form', gameNightInput([$field => $value]))->call('save')
        ->assertHasErrors(['form.'.$field])->assertSee($message);

    $this->assertDatabaseCount('game_nights', 0);
    $this->assertDatabaseCount('game_night_series', 0);
})->with([
    'blank title' => ['title', '  ', 'required'],
    'long title' => ['title', str_repeat('a', 151), '150'],
    'blank location' => ['location', '  ', 'required'],
    'long location' => ['location', str_repeat('a', 256), '255'],
    'long description' => ['description', str_repeat('a', 5001), '5000'],
    'long games' => ['games', str_repeat('a', 2001), '2000'],
    'no host seat' => ['capacity', 0, 'at least 1'],
    'too many seats' => ['capacity', 101, '100'],
    'fractional seats' => ['capacity', '2.5', 'integer'],
    'invalid date' => ['date', '2027-02-30', 'format'],
    'past date' => ['date', '2026-12-08', 'must start in the future'],
    'invalid start time' => ['startTime', '25:00', 'format'],
    'end before start' => ['endTime', '17:00', 'End time must be after'],
    'equal end and start' => ['endTime', '18:00', 'End time must be after'],
    'invalid timezone' => ['timezone', 'Fake/Timezone', 'valid timezone'],
    'unsupported frequency' => ['frequency', 'daily', 'invalid'],
]);

test('repeating schedules require a bounded valid end date', function (string $until, string $message) {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form', gameNightInput(['frequency' => 'monthly', 'repeatUntil' => $until]))->call('save')
        ->assertHasErrors(['form.repeatUntil'])->assertSee($message);

    $this->assertDatabaseCount('game_nights', 0);
    $this->assertDatabaseCount('game_night_series', 0);
})->with([
    'missing' => ['', 'required'],
    'before first date' => ['2027-01-15', 'after or equal'],
    'too far' => ['2030-01-16', 'within two years'],
]);

test('nonexistent daylight saving times roll back the whole series', function () {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form', gameNightInput(['date' => '2027-03-07', 'startTime' => '02:30', 'endTime' => '05:00', 'frequency' => 'weekly', 'repeatUntil' => '2027-03-21']))
        ->call('save')->assertHasErrors(['form.startTime'])->assertSee('2027-03-14');

    $this->assertDatabaseCount('game_nights', 0);
    $this->assertDatabaseCount('game_night_series', 0);
});

test('hosts can move one occurrence without changing its series', function () {
    $group = Group::factory()->create();
    createGameNightSchedule($group, ['frequency' => 'monthly', 'repeatUntil' => '2027-03-31']);
    $night = GameNight::query()->where('scheduled_date', '2027-02-20')->sole();

    Livewire::actingAs($group->owner)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.date', '2027-02-27')->set('form.location', 'Another room')->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'scheduled_date' => '2027-02-20', 'starts_at' => '2027-02-28 00:00:00', 'is_exception' => true, 'location' => 'Another room']);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-01-16', 'starts_at' => '2027-01-17 00:00:00', 'location' => 'The game room']);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-03-20', 'starts_at' => '2027-03-20 23:00:00', 'location' => 'The game room']);
});

test('future edits preserve earlier customized canceled and unrelated events', function () {
    $group = Group::factory()->create();
    createGameNightSchedule($group, ['frequency' => 'monthly', 'repeatUntil' => '2027-06-30']);
    $night = GameNight::query()->where('scheduled_date', '2027-02-20')->sole();
    $custom = GameNight::query()->where('scheduled_date', '2027-03-20')->sole();
    $custom->update(['is_exception' => true, 'location' => 'Special location']);
    $canceled = GameNight::query()->where('scheduled_date', '2027-04-17')->sole();
    $canceled->update(['canceled_at' => now()]);
    $other = GameNight::factory()->for($group)->create();

    Livewire::actingAs($group->owner)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('scope', 'future')->set('form.location', 'New location')->set('form.startTime', '19:00')
        ->set('form.date', '2027-02-28')->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'location' => 'New location', 'starts_at' => '2027-02-21 01:00:00']);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-05-15', 'location' => 'New location', 'starts_at' => '2027-05-16 00:00:00']);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-01-16', 'location' => 'The game room']);
    $this->assertDatabaseHas('game_nights', ['id' => $custom->id, 'location' => 'Special location']);
    $this->assertDatabaseHas('game_nights', ['id' => $canceled->id, 'location' => 'The game room', 'canceled_at' => $canceled->fresh()->canceled_at]);
    $this->assertDatabaseHas('game_nights', ['id' => $other->id, 'location' => 'The game room']);
});

test('canceling one date preserves the rest of the schedule', function () {
    $group = Group::factory()->create();
    createGameNightSchedule($group, ['frequency' => 'monthly', 'repeatUntil' => '2027-03-31']);
    $night = GameNight::query()->where('scheduled_date', '2027-02-20')->sole();

    Livewire::actingAs($group->owner)->test('pages::game-nights.show', ['gameNight' => $night])
        ->call('cancel')->assertHasNoErrors()->assertSee('This game night has been canceled.');

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'canceled_at' => now(), 'is_exception' => true]);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-01-16', 'canceled_at' => null]);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-03-20', 'canceled_at' => null]);
});

test('canceling future dates includes customized dates but preserves earlier and unrelated events', function () {
    $group = Group::factory()->create();
    createGameNightSchedule($group, ['frequency' => 'monthly', 'repeatUntil' => '2027-03-31']);
    $night = GameNight::query()->where('scheduled_date', '2027-02-20')->sole();
    $custom = GameNight::query()->where('scheduled_date', '2027-03-20')->sole();
    $custom->update(['is_exception' => true]);
    $other = GameNight::factory()->for($group)->create();

    Livewire::actingAs($group->owner)->test('pages::game-nights.show', ['gameNight' => $night])
        ->set('scope', 'future')->call('cancel')->assertHasNoErrors();

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'canceled_at' => now()]);
    $this->assertDatabaseHas('game_nights', ['id' => $custom->id, 'canceled_at' => now()]);
    $this->assertDatabaseHas('game_nights', ['scheduled_date' => '2027-01-16', 'canceled_at' => null]);
    $this->assertDatabaseHas('game_nights', ['id' => $other->id, 'canceled_at' => null]);
});

test('hosts can edit and cancel a standalone night', function () {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.capacity', 1)->set('form.title', 'Just a solo game')->call('save')->assertHasNoErrors();
    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'title' => 'Just a solo game', 'capacity' => 1, 'is_exception' => false]);
    Livewire::actingAs($night->host)->test('pages::game-nights.show', ['gameNight' => $night])->call('cancel')->assertHasNoErrors();

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'canceled_at' => now()]);
});

test('invalid update scopes do not change an event', function (string $scope) {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('scope', $scope)->set('form.title', 'Changed')->call('save')->assertHasErrors(['scope']);

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'title' => $night->title]);
})->with(['future', 'all', '']);

test('only active group members can create or see game nights', function (bool $pending) {
    $night = GameNight::factory()->create();
    $user = User::factory()->create();
    if ($pending) {
        GroupMembership::factory()->for($night->group)->for($user)->create();
    }

    $this->actingAs($user)->get(route('game-nights.create', $night->group))->assertNotFound();
    $this->get(route('game-nights.show', $night))->assertNotFound();
    $this->get(route('game-nights.edit', $night))->assertNotFound();
    $this->get(route('game-nights.index'))->assertOk()->assertDontSee($night->title);
})->with([true, false]);

test('only the host can edit or cancel a game night', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $night = GameNight::factory()->for($membership->group)->create();

    $this->actingAs($membership->user)->get(route('game-nights.edit', $night))->assertForbidden();
    Livewire::actingAs($membership->user)->test('pages::game-nights.show', ['gameNight' => $night])
        ->call('cancel')->assertForbidden();

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'canceled_at' => null]);
});

test('group owners do not gain editing rights over another members event', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $night = GameNight::factory()->for($membership->group)->for($membership->user, 'host')->create();

    expect(Gate::forUser($membership->user)->allows('update', $night))->toBeTrue();
    expect(Gate::forUser($membership->group->owner)->allows('update', $night))->toBeFalse();
    $this->actingAs($membership->group->owner)->get(route('game-nights.edit', $night))->assertForbidden();
});

test('canceled or past game nights cannot be edited', function (string $state) {
    $night = GameNight::factory()->create($state === 'canceled' ? ['canceled_at' => now()] : ['starts_at' => now()->subDay(), 'ends_at' => now()->subHours(20)]);

    $this->actingAs($night->host)->get(route('game-nights.edit', $night))->assertForbidden();
    $this->get(route('game-nights.show', $night))->assertOk()->assertDontSee('Edit game night');
})->with(['canceled', 'past']);

test('removed members cannot save from a previously opened creation form', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $component = Livewire::actingAs($membership->user)->test('pages::game-nights.create', ['group' => $membership->group])
        ->set('form', gameNightInput());
    $membership->delete();

    $component->call('save')->assertNotFound();

    $this->assertDatabaseCount('game_nights', 0);
});

test('calendar and upcoming list show only accessible events in the selected timezone', function () {
    $group = Group::factory()->create();
    $night = GameNight::factory()->for($group)->create(['title' => 'Visible night', 'starts_at' => '2027-01-17 00:00:00', 'ends_at' => '2027-01-17 04:00:00']);
    GameNight::factory()->create(['title' => 'Secret night']);

    $page = Livewire::actingAs($group->owner)->test('pages::game-nights.index')
        ->assertSee('Visible night')->assertDontSee('Secret night')
        ->set('selectedDate', '2027-01-16');
    expect($page->instance()->gameNights->getCollection()->modelKeys())->toBe([$night->id]);
    $page->set('selectedDate', '2027-01-17');
    expect($page->instance()->gameNights->total())->toBe(0);
    $page->set('calendarTimezone', 'UTC');
    expect($page->instance()->gameNights->getCollection()->modelKeys())->toBe([$night->id]);
});

test('group filtering hides other groups events even if a private id is supplied', function () {
    $user = User::factory()->create();
    $first = GameNight::factory()->for(Group::factory()->for($user, 'owner'))->create(['title' => 'First group night']);
    $second = GameNight::factory()->for(Group::factory()->for($user, 'owner'))->create(['title' => 'Second group night']);
    $private = GameNight::factory()->create(['title' => 'Private night']);

    Livewire::actingAs($user)->test('pages::game-nights.index')
        ->set('groupFilter', (string) $first->group_id)->assertSee('First group night')->assertDontSee('Second group night')
        ->set('groupFilter', (string) $private->group_id)->assertDontSee('Private night');
});

test('game night free text is escaped in details and listings', function () {
    $night = GameNight::factory()->create([
        'title' => '<script>title()</script>', 'location' => '<script>location()</script>',
        'games' => '<script>games()</script>', 'description' => '<script>description()</script>',
    ]);

    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()
        ->assertSee($night->title)->assertSee($night->location)->assertSee($night->games)->assertSee($night->description)
        ->assertDontSee($night->title, false)->assertDontSee($night->location, false)->assertDontSee($night->games, false)->assertDontSee($night->description, false);
    $this->get(route('game-nights.index'))->assertOk()->assertSee($night->title)->assertDontSee($night->title, false);
});

test('invalid calendar filters show validation errors without breaking the page', function (string $field, string $value) {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::game-nights.index')
        ->set($field, $value)->assertHasErrors([$field])->assertSee('Game nights');
})->with([
    'invalid date' => ['selectedDate', 'not-a-date'],
    'invalid calendar timezone' => ['calendarTimezone', 'Fake/Timezone'],
    'invalid group id' => ['groupFilter', 'not-an-id'],
]);

test('invalid edits leave existing event details unchanged', function () {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.capacity', 0)->set('form.title', 'Changed')->call('save')->assertHasErrors(['form.capacity']);

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'title' => $night->title, 'capacity' => 6]);
});

test('future edits roll back all occurrences when a later date has an invalid local time', function () {
    $group = Group::factory()->create();
    createGameNightSchedule($group, ['date' => '2027-03-07', 'frequency' => 'weekly', 'repeatUntil' => '2027-03-21']);
    $night = GameNight::query()->orderBy('scheduled_date')->firstOrFail();

    Livewire::actingAs($group->owner)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('scope', 'future')->set('form.startTime', '02:30')->set('form.location', 'Changed')->call('save')
        ->assertHasErrors(['form.startTime']);

    $this->assertDatabaseMissing('game_nights', ['location' => 'Changed']);
    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'starts_at' => '2027-03-08 00:00:00']);
});

test('invalid cancellation scopes do not cancel a standalone event', function () {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.show', ['gameNight' => $night])
        ->set('scope', 'future')->call('cancel')->assertHasErrors(['scope']);

    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'canceled_at' => null]);
});

test('canceled nights remain visible with their calendar status', function () {
    $night = GameNight::factory()->canceled()->create(['starts_at' => '2027-01-17 00:00:00', 'ends_at' => '2027-01-17 04:00:00']);

    $component = Livewire::actingAs($night->host)->test('pages::game-nights.index')
        ->set('displayMonth', '2027-01')->assertSee($night->title)->assertSee('Canceled');

    expect($component->get('calendarMetadata'))->toBe(['2027-01-16' => ['subtext' => '1', 'variant' => 'danger']]);
});
