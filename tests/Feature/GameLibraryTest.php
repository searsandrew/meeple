<?php

use App\Actions\BoardGameGeek;
use App\Actions\ManageBggCollection;
use App\Actions\ManageGameLibrary;
use App\Jobs\ImportBggCollection;
use App\Models\BggCollectionStatus;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-11 12:00:00');
    config(['services.bgg.token' => null]);
    Cache::flush();
    Http::preventStrayRequests();
});

test('players without BGG accounts can save and select a local owned game', function () {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::collection')->set('gameName', 'My homemade game')->call('addGame')->assertHasNoErrors()->assertSee('My homemade game');
    $game = $group->owner->collectionGames()->sole();
    expect($game->bgg_id)->toBeNull();
    expect($game->bggUrl())->toBeNull();
    Livewire::test('game-picker', ['groupId' => $group->id])->call('addFromCollection', $game->id)->assertSet('value', [$game->id]);
    Livewire::test('pages::game-nights.create', ['group' => $group])->set('form.title', 'Local games')->set('form.location', 'Home')->set('form.date', '2027-01-16')->set('form.gameIds', [$game->id])->call('save')->assertHasNoErrors();
    $night = GameNight::query()->sole();
    $this->get(route('game-nights.show', $night))->assertOk()->assertSee('My homemade game')->assertDontSee('https://boardgamegeek.com/boardgame/', false);
    Http::assertNothingSent();
});

test('manual library entries normalize whitespace and case without duplicates', function () {
    $user = User::factory()->create();
    $library = app(ManageGameLibrary::class);

    $first = $library->add($user, '  My   Game ');
    $second = $library->add($user, 'my game');

    expect($second->id)->toBe($first->id);
    expect($user->collectionGames()->count())->toBe(1);
    $this->assertDatabaseCount('games', 1);
});

test('a manual game can be created and selected directly in the picker', function () {
    $group = Group::factory()->create();

    $picker = Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])->set('gameName', 'Local favorite')->call('addManualGame')->assertHasNoErrors()->assertSee('Local favorite');

    expect($picker->get('value'))->toBe($group->owner->collectionGames()->pluck('games.id')->all());
    Http::assertNothingSent();
});

test('event manual names become owned games only after a successful save', function () {
    $group = Group::factory()->create();
    $page = Livewire::actingAs($group->owner)->test('pages::game-nights.create', ['group' => $group])
        ->set('form.title', 'Games')->set('form.location', 'Home')->set('form.date', '2027-01-16')->set('form.games', "Homemade\nAnother game\nHomemade");

    $page->set('form.endTime', '17:00')->call('save')->assertHasErrors('form.endTime');
    expect($group->owner->collectionGames()->count())->toBe(0);
    $page->set('form.endTime', '22:00')->call('save')->assertHasNoErrors();
    expect($group->owner->collectionGames()->pluck('name')->all())->toBe(['Another game', 'Homemade']);
    $this->assertDatabaseCount('game_nights', 1);
});

test('changing BGG usernames preserves manual ownership including games also found on BGG', function () {
    $user = User::factory()->create(['bgg_username' => 'old-name']);
    $imported = Game::factory()->create(['name' => 'Cascadia']);
    $user->collectionGames()->attach($imported);
    $local = app(ManageGameLibrary::class)->add($user, 'Homemade');
    app(ManageGameLibrary::class)->add($user, 'Cascadia');

    app(ManageBggCollection::class)->saveUsername($user, 'new-name');

    expect($user->collectionGames()->pluck('games.id')->all())->toBe([$imported->id, $local->id]);
});

test('BGG refresh preserves manual entries and removes only obsolete imported ownership', function () {
    config(['services.bgg.token' => 'test-token']);
    $user = User::factory()->create(['bgg_username' => 'player', 'bgg_import_token' => 'token', 'bgg_collection_status' => BggCollectionStatus::Queued, 'bgg_collection_requested_at' => now()]);
    $old = Game::factory()->create();
    $user->collectionGames()->attach($old);
    $local = app(ManageGameLibrary::class)->add($user, 'Homemade');
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response('<items totalitems="0"/>')]);

    (new ImportBggCollection($user->id, 'token', 'player', now()->addMinutes(15)->getTimestamp()))->handle(app(BoardGameGeek::class));

    expect($user->fresh()->collectionGames()->pluck('games.id')->all())->toBe([$local->id]);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
});

test('private local games are hidden from other players and rejected as forged event selections', function () {
    $other = User::factory()->create();
    $private = app(ManageGameLibrary::class)->add($other, 'Secret homemade game');
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])->set('value', [$private->id])->assertDontSee('Secret homemade game');
    Livewire::test('pages::game-nights.create', ['group' => $group])->set('form.title', 'Games')->set('form.location', 'Home')->set('form.date', '2027-01-16')
        ->set('form.gameIds', [$private->id])->call('save')->assertHasErrors('form.gameIds.0');
    $this->assertDatabaseCount('game_nights', 0);
});

test('queued processing and stalled imports provide visible status without contacting BGG', function () {
    $user = User::factory()->create(['bgg_username' => 'player', 'bgg_collection_status' => BggCollectionStatus::Queued, 'bgg_collection_requested_at' => now()->subMinutes(2)]);

    $page = Livewire::actingAs($user)->test('pages::collection')->assertSee('Waiting to start')->assertSee('Background processing has not started')->call('checkImport');
    $user->bgg_collection_status = BggCollectionStatus::Processing;
    $user->save();
    $page->call('checkImport')->assertSee('Downloading and saving your collection');
    Http::assertNothingSent();
});

test('local names are escaped and invalid names are not saved', function () {
    $user = User::factory()->create();
    $page = Livewire::actingAs($user)->test('pages::collection');

    $page->set('gameName', ' ')->call('addGame')->assertHasErrors('gameName');
    $page->set('gameName', str_repeat('a', 256))->call('addGame')->assertHasErrors('gameName');
    $this->assertDatabaseCount('games', 0);
    $page->set('gameName', '<script>owned()</script>')->call('addGame')->assertHasNoErrors()->assertDontSee('<script>owned()</script>', false)->assertSee('&lt;script&gt;owned()', false);
});

test('manual BGG ownership survives an empty BGG export', function () {
    config(['services.bgg.token' => 'test-token']);
    $user = User::factory()->create(['bgg_username' => 'player', 'bgg_import_token' => 'token', 'bgg_collection_status' => BggCollectionStatus::Queued, 'bgg_collection_requested_at' => now()]);
    $game = Game::factory()->create(['name' => 'Cascadia']);
    $user->collectionGames()->attach($game);
    app(ManageGameLibrary::class)->add($user, 'cascadia');
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response('<items totalitems="0"/>')]);

    (new ImportBggCollection($user->id, 'token', 'player', now()->addMinutes(15)->getTimestamp()))->handle(app(BoardGameGeek::class));

    expect($user->fresh()->collectionGames()->pluck('games.id')->all())->toBe([$game->id]);
});

test('a running import clears stale waiting text before fetching and saving', function () {
    config(['services.bgg.token' => 'test-token']);
    $user = User::factory()->create(['bgg_username' => 'player', 'bgg_import_token' => 'token', 'bgg_collection_status' => BggCollectionStatus::Waiting, 'bgg_collection_requested_at' => now(), 'bgg_collection_error' => 'BGG is preparing your collection.']);
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => function () use ($user) {
        expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Processing);
        expect($user->fresh()->bgg_collection_error)->toBeNull();

        return Http::response('<items totalitems="0"/>');
    }]);

    (new ImportBggCollection($user->id, 'token', 'player', now()->addMinutes(15)->getTimestamp()))->handle(app(BoardGameGeek::class));

    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
});
