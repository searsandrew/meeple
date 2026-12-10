<?php

use App\Models\Game;
use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\GameNightSeries;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\User;
use App\Notifications\GameNightChanged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 12:00:00');
    config(['services.bgg.token' => null]);
    Cache::flush();
    Http::preventStrayRequests();
});

test('hosts can create repeating schedules with BGG selections and manual games', function () {
    $group = Group::factory()->create();
    $game = Game::factory()->create(['name' => 'Cascadia']);

    Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form.title', 'Monthly games')->set('form.location', 'Home')->set('form.date', '2027-01-16')
        ->set('form.frequency', 'monthly')->set('form.repeatUntil', '2027-03-20')
        ->set('form.games', 'Homemade game')->set('form.gameIds', [$game->id])->call('save')->assertHasNoErrors();

    $this->assertDatabaseCount('game_nights', 3);
    $this->assertDatabaseCount('game_game_night', 3);
    foreach (GameNight::all() as $night) {
        expect($night->gameNames())->toBe("Homemade game\nCascadia");
    }
});

test('editing one date changes its games and preserves other dates and manual names', function () {
    $series = GameNightSeries::factory()->create();
    $night = GameNight::factory()->for($series, 'series')->create(['games' => 'Local favorite']);
    $otherDate = GameNight::factory()->for($night->group)->for($night->host, 'host')->for($series, 'series')->create(['scheduled_date' => '2027-02-20']);
    $original = Game::factory()->create();
    $replacement = Game::factory()->create();
    $night->selectedGames()->attach($original);
    $otherDate->selectedGames()->attach($original);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->assertSet('form.gameIds', [$original->id])->set('form.gameIds', [$replacement->id])->call('save')->assertHasNoErrors();

    expect($night->fresh()->selectedGames->modelKeys())->toBe([$replacement->id]);
    expect($night->fresh()->games)->toBe('Local favorite');
    expect($night->fresh()->is_exception)->toBeTrue();
    expect($otherDate->fresh()->selectedGames->modelKeys())->toBe([$original->id]);
});

test('future edits preserve customized and canceled game selections', function () {
    $series = GameNightSeries::factory()->create();
    $night = GameNight::factory()->for($series, 'series')->create(['scheduled_date' => '2027-01-16', 'starts_at' => '2027-01-16 18:00:00', 'ends_at' => '2027-01-16 22:00:00']);
    $future = GameNight::factory()->for($night->group)->for($night->host, 'host')->for($series, 'series')->create(['scheduled_date' => '2027-02-20']);
    $custom = GameNight::factory()->for($night->group)->for($night->host, 'host')->for($series, 'series')->create(['scheduled_date' => '2027-03-20', 'is_exception' => true]);
    $canceled = GameNight::factory()->for($night->group)->for($night->host, 'host')->for($series, 'series')->create(['scheduled_date' => '2027-04-17', 'canceled_at' => now()]);
    $original = Game::factory()->create();
    $replacement = Game::factory()->create();
    foreach ([$night, $future, $custom, $canceled] as $date) {
        $date->selectedGames()->attach($original);
    }

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('scope', 'future')->set('form.gameIds', [$replacement->id])->call('save')->assertHasNoErrors();

    expect($night->fresh()->selectedGames->modelKeys())->toBe([$replacement->id]);
    expect($future->fresh()->selectedGames->modelKeys())->toBe([$replacement->id]);
    expect($custom->fresh()->selectedGames->modelKeys())->toBe([$original->id]);
    expect($canceled->fresh()->selectedGames->modelKeys())->toBe([$original->id]);
});

test('removing a selected game updates the calendar version and notifies invitees', function () {
    $night = GameNight::factory()->create();
    $membership = GroupMembership::factory()->for($night->group)->accepted()->create();
    GameNightInvitation::factory()->for($night)->for($membership->user)->create();
    $game = Game::factory()->create();
    $night->selectedGames()->attach($game);
    Notification::fake();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.gameIds', [])->call('save')->assertHasNoErrors();

    $this->assertDatabaseCount('game_game_night', 0);
    expect($night->fresh()->calendar_sequence)->toBe(1);
    Notification::assertSentTo($membership->user, GameNightChanged::class);
});

test('unchanged BGG selections do not increment the calendar version or send notifications', function () {
    $night = GameNight::factory()->create();
    $game = Game::factory()->create();
    $night->selectedGames()->attach($game);
    Notification::fake();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])->call('save')->assertHasNoErrors();

    expect($night->fresh()->calendar_sequence)->toBe(0);
    Notification::assertNothingSent();
});

test('invalid selections cannot be saved', function (array $ids, string $field) {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.gameIds', $ids)->call('save')->assertHasErrors($field);

    $this->assertDatabaseCount('game_game_night', 0);
    expect($night->fresh()->calendar_sequence)->toBe(0);
})->with([
    'missing game' => [[999999], 'form.gameIds.0'], 'not an integer' => [['invalid'], 'form.gameIds.0'],
    'too many games' => [range(1, 21), 'form.gameIds'], 'nested input' => [[[1]], 'form.gameIds.0'],
]);

test('duplicate selections are rejected', function () {
    $night = GameNight::factory()->create();
    $game = Game::factory()->create();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.gameIds', [$game->id, $game->id])->call('save')->assertHasErrors('form.gameIds.0');

    $this->assertDatabaseCount('game_game_night', 0);
});

test('saved BGG details render and appear in calendar downloads while offline', function () {
    $night = GameNight::factory()->create(['games' => 'Homemade game']);
    $game = Game::factory()->create(['name' => 'Cascadia', 'year_published' => 2021, 'playing_time' => 45, 'bgg_id' => 295947, 'thumbnail_url' => 'https://cf.geekdo-images.com/cover.jpg']);
    $night->selectedGames()->attach($game);

    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()
        ->assertSee('Cascadia')->assertSee('2021')->assertSee('1–4 players')->assertSee('About 45 minutes')
        ->assertSee('https://boardgamegeek.com/boardgame/295947')->assertSee('https://cf.geekdo-images.com/cover.jpg');
    $calendar = $this->get(route('game-nights.calendar', $night))->assertOk()->getContent();
    expect(str_replace("\r\n ", '', $calendar))->toContain('Homemade game\\nCascadia');
});

test('game changes include BGG titles in update emails', function () {
    $night = GameNight::factory()->create(['games' => null]);
    $membership = GroupMembership::factory()->for($night->group)->accepted()->create();
    GameNightInvitation::factory()->for($night)->for($membership->user)->create();
    $game = Game::factory()->create(['name' => 'Cascadia']);
    $night->selectedGames()->attach($game);

    $mail = (new GameNightChanged([$night->id => $night->calendar_sequence], false))->toMail($membership->user);

    expect($mail->introLines)->toContain('Games: Cascadia');
});

test('manual entry remains available without a token and saved selections can be removed', function () {
    $night = GameNight::factory()->create(['games' => 'Cascadia']);
    $game = Game::factory()->create();
    $night->selectedGames()->attach($game);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->assertSet('form.games', 'Cascadia')->assertSee('Other games / manual entry');
    Livewire::test('game-picker', ['groupId' => $night->group_id, 'gameNightId' => $night->id])
        ->set('value', [$game->id])->assertSee('BoardGameGeek search is unavailable')
        ->assertSee($game->name)->call('remove', $game->id)->assertSet('value', []);

    expect($night->fresh()->selectedGames->modelKeys())->toBe([$game->id]);
});

test('hosts can search and select games before saving without attaching them early', function () {
    config(['services.bgg.token' => 'test-token']);
    $group = Group::factory()->create();
    Http::fake([
        'boardgamegeek.com/xmlapi2/search*' => Http::response('<items><item id="295947" type="boardgame"><name value="Cascadia"/><yearpublished value="2021"/></item></items>'),
        'boardgamegeek.com/xmlapi2/thing*' => Http::response('<items><item id="295947" type="boardgame"><name type="primary" value="Cascadia"/></item></items>'),
    ]);
    $picker = Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])
        ->set('bggSearch', 'Cascadia')->call('search')->assertHasNoErrors()->assertSee('Cascadia');
    $this->travel(6)->seconds();

    $picker->call('add', 295947)->assertHasNoErrors()->assertSee('Added')->assertSet('value', [Game::query()->sole()->id]);
    $picker->call('add', 295947)->assertHasNoErrors()->assertSet('value', [Game::query()->sole()->id]);

    $this->assertDatabaseCount('game_game_night', 0);
    $this->assertDatabaseCount('game_nights', 0);
    Http::assertSentCount(2);
});

test('search errors preserve current selections and show a manual fallback', function () {
    config(['services.bgg.token' => 'test-token']);
    $group = Group::factory()->create();
    $game = Game::factory()->create();
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('Busy', 503)]);

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])
        ->set('value', [$game->id])->set('bggSearch', 'Cascadia')->call('search')->assertHasErrors('bggSearch')
        ->assertSee('enter the game manually')->assertSet('value', [$game->id]);
});

test('empty results offer another search or manual entry', function () {
    config(['services.bgg.token' => 'test-token']);
    $group = Group::factory()->create();
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('<items/>')]);

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])
        ->set('bggSearch', 'unknown')->call('search')->assertHasNoErrors()->assertSee('No games found.');
});

test('unsearched ids cannot trigger imports', function () {
    $group = Group::factory()->create();
    Http::fake(['boardgamegeek.com/xmlapi2/thing*' => Http::response('<items/>')]);

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])
        ->call('add', 295947)->assertHasErrors('bggSearch')->assertSee('Search for the game before adding it.');

    Http::assertNothingSent();
    $this->assertDatabaseCount('games', 0);
});

test('picker validates search length', function (string $query) {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])
        ->set('bggSearch', $query)->call('search')->assertHasErrors('bggSearch');
})->with(['', 'a', '  ', str_repeat('a', 101)]);

test('picker refuses searches after group membership is removed', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $picker = Livewire::actingAs($membership->user)->test('game-picker', ['groupId' => $membership->group_id])->set('bggSearch', 'Cascadia');
    $membership->delete();

    $picker->call('search')->assertNotFound();
});

test('outsiders cannot access a groups game picker', function () {
    $group = Group::factory()->create();

    Livewire::actingAs(User::factory()->create())->test('game-picker', ['groupId' => $group->id])->assertNotFound();
});

test('group members cannot change another hosts event game selection', function () {
    $night = GameNight::factory()->create();
    $membership = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($membership->user)->test('game-picker', ['groupId' => $night->group_id, 'gameNightId' => $night->id])->assertForbidden();
});

test('canceled or started nights reject stale game searches', function (string $state) {
    $night = GameNight::factory()->create();
    $picker = Livewire::actingAs($night->host)->test('game-picker', ['groupId' => $night->group_id, 'gameNightId' => $night->id])->set('bggSearch', 'Cascadia');
    $night->update($state === 'canceled' ? ['canceled_at' => now()] : ['starts_at' => now()->subMinute()]);

    $picker->call('search')->assertForbidden();
})->with(['canceled', 'started']);

test('game names are escaped on event pages and in picker selections', function () {
    $night = GameNight::factory()->create();
    $game = Game::factory()->create(['name' => '<script>unsafe()</script>']);
    $night->selectedGames()->attach($game);

    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()->assertSee($game->name)->assertDontSee($game->name, false);
    Livewire::test('game-picker', ['groupId' => $night->group_id])->set('value', [$game->id])->assertSee($game->name)->assertDontSee($game->name, false);
});

test('picker limits BGG requests per user even for cached queries', function () {
    config(['services.bgg.token' => 'test-token']);
    $group = Group::factory()->create();
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('<items/>')]);
    $picker = Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])->set('bggSearch', 'Cascadia');
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $picker->call('search')->assertHasNoErrors();
    }

    $picker->call('search')->assertHasErrors('bggSearch')->assertSee('Please wait a minute');

    Http::assertSentCount(1);
});

test('picker caps the number of selected games before importing another', function () {
    config(['services.bgg.token' => 'test-token']);
    $group = Group::factory()->create();
    $games = Game::factory()->count(20)->create();
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('<items><item id="295947" type="boardgame"><name value="Cascadia"/></item></items>')]);
    $picker = Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])
        ->set('value', $games->modelKeys())->set('bggSearch', 'Cascadia')->call('search')->assertHasNoErrors();

    $picker->call('add', 295947)->assertHasErrors('bggSearch')->assertSee('Choose up to 20 BGG games');

    Http::assertSentCount(1);
    $this->assertDatabaseCount('games', 20);
});

test('search credentials are not exposed in page markup', function () {
    config(['services.bgg.token' => 'private-bgg-test-token']);
    $group = Group::factory()->create();

    $this->actingAs($group->owner)->get(route('game-nights.create', $group))->assertOk()
        ->assertSee('Search BoardGameGeek')->assertSee('powered-by-bgg.png')->assertDontSee('private-bgg-test-token', false);
});
