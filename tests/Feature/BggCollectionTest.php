<?php

use App\Actions\BoardGameGeek;
use App\Actions\ManageBggCollection;
use App\Jobs\ImportBggCollection;
use App\Models\BggCollectionStatus;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\Group;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 20:00:00');
    config(['services.bgg.token' => 'test-token']);
    Cache::flush();
    Http::preventStrayRequests();
});

afterEach(function () {
    Sleep::fake(false);
});

function ownedGameXml(int $id = 295947, string $name = 'Cascadia', string $own = '1'): string
{
    return '<item objecttype="thing" objectid="'.$id.'" subtype="boardgame"><name>'.htmlspecialchars($name).'</name><yearpublished>2021</yearpublished><thumbnail>https://cf.geekdo-images.com/cover.jpg</thumbnail><stats minplayers="1" maxplayers="4" playingtime="45"/><status own="'.$own.'"/></item>';
}

function ownedCollectionXml(string $items, int $total = 1): string
{
    return '<items totalitems="'.$total.'">'.$items.'</items>';
}

function collectionImportUser(array $attributes = []): User
{
    return User::factory()->create(array_replace([
        'bgg_username' => 'boardgamer', 'bgg_import_token' => '0c7c7066-9574-40e1-900e-b68494966ad9',
        'bgg_collection_status' => BggCollectionStatus::Queued, 'bgg_collection_requested_at' => now(),
    ], $attributes));
}

function collectionImportJob(User $user): ImportBggCollection
{
    return (new ImportBggCollection($user->id, $user->bgg_import_token, $user->bgg_username, now()->addMinutes(15)->getTimestamp()))->withFakeQueueInteractions();
}

test('collection pages require verified sign in', function () {
    $this->get(route('collection.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('collection.index'))->assertRedirect(route('verification.notice'));
});

test('users can save their own username without starting an import', function () {
    $user = User::factory()->create();
    $other = User::factory()->create(['bgg_username' => 'other-gamer']);
    Queue::fake([ImportBggCollection::class]);

    Livewire::actingAs($user)->test('pages::collection')->set('bggUsername', ' boardgamer ')->call('saveUsername')->assertHasNoErrors()->assertSet('bggUsername', 'boardgamer');

    $this->assertDatabaseHas('users', ['id' => $user->id, 'bgg_username' => 'boardgamer', 'bgg_collection_status' => 'idle']);
    $this->assertDatabaseHas('users', ['id' => $other->id, 'bgg_username' => 'other-gamer']);
    Queue::assertNothingPushed();
});

test('invalid username values are rejected', function (string $username) {
    $user = User::factory()->create(['bgg_username' => 'boardgamer']);

    Livewire::actingAs($user)->test('pages::collection')->set('bggUsername', $username)->call('saveUsername')->assertHasErrors('bggUsername');

    expect($user->fresh()->bgg_username)->toBe('boardgamer');
})->with(['too long' => str_repeat('x', 101), 'control characters' => "game\nuser", 'profile URL' => 'https://boardgamegeek.com/user/boardgamer']);

test('saving the same username preserves the imported collection', function () {
    $user = collectionImportUser(['bgg_collection_status' => BggCollectionStatus::Ready, 'bgg_collection_synced_at' => now()]);
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);

    Livewire::actingAs($user)->test('pages::collection')->call('saveUsername')->assertHasNoErrors();

    expect($user->fresh()->collectionGames->modelKeys())->toBe([$game->id]);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
});

test('changing or clearing usernames invalidates imports while preserving scheduled games', function (string $username) {
    $user = collectionImportUser();
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);
    $night = GameNight::factory()->create();
    $night->selectedGames()->attach($game);
    $job = collectionImportJob($user);

    Livewire::actingAs($user)->test('pages::collection')->set('bggUsername', $username)->call('saveUsername')->assertHasNoErrors();
    $job->handle(app(BoardGameGeek::class));

    $this->assertDatabaseCount('game_user', 0);
    expect($user->fresh()->bgg_import_token)->toBeNull();
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::NotImported);
    expect($user->fresh()->bgg_username)->toBe($username === '' ? null : $username);
    expect($night->fresh()->selectedGames->modelKeys())->toBe([$game->id]);
})->with(['another-gamer', '']);

test('refresh queues one import with a deadline and avoids duplicate clicks', function () {
    $user = User::factory()->create(['bgg_username' => 'boardgamer']);
    Queue::fake([ImportBggCollection::class]);

    Livewire::actingAs($user)->test('pages::collection')->call('refreshCollection')->call('refreshCollection')->assertHasNoErrors()->assertSee('Import in progress');

    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Queued);
    Queue::assertPushed(ImportBggCollection::class, fn ($job) => $job->userId === $user->id
        && $job->token === $user->fresh()->bgg_import_token && $job->username === 'boardgamer'
        && $job->expiresAt === now()->addMinutes(15)->getTimestamp() && $job->afterCommit);
    Queue::assertPushed(ImportBggCollection::class, 1);
});

test('refresh requires a saved username', function () {
    $user = User::factory()->create();
    Queue::fake([ImportBggCollection::class]);

    Livewire::actingAs($user)->test('pages::collection')->call('refreshCollection')->assertHasErrors('bggUsername')->assertSee('Save your BGG username before importing.');

    Queue::assertNothingPushed();
});

test('missing API configuration preserves saved collections', function () {
    config(['services.bgg.token' => null]);
    $user = collectionImportUser(['bgg_collection_status' => BggCollectionStatus::Ready]);
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);
    Queue::fake([ImportBggCollection::class]);

    Livewire::actingAs($user)->test('pages::collection')->assertSee('BGG imports are unavailable')->assertSee($game->name)
        ->call('refreshCollection')->assertHasErrors('collection');

    expect($user->fresh()->collectionGames->modelKeys())->toBe([$game->id]);
    Queue::assertNothingPushed();
});

test('completed imports cannot be refreshed more than once a minute', function () {
    $user = User::factory()->create(['bgg_username' => 'boardgamer']);
    Queue::fake([ImportBggCollection::class]);
    app(ManageBggCollection::class)->refresh($user, app(BoardGameGeek::class));
    $user->refresh();
    $user->bgg_collection_status = BggCollectionStatus::Ready;
    $user->save();

    Livewire::actingAs($user)->test('pages::collection')->call('refreshCollection')->assertHasErrors('collection')->assertSee('Please wait a minute');

    Queue::assertPushed(ImportBggCollection::class, 1);
});

test('expired imports can be restarted with a new token', function () {
    $user = collectionImportUser(['bgg_collection_requested_at' => now()->subMinutes(16)]);
    $oldToken = $user->bgg_import_token;
    Queue::fake([ImportBggCollection::class]);

    Livewire::actingAs($user)->test('pages::collection')->assertSee('This import has not finished')->call('refreshCollection')->assertHasNoErrors();

    expect($user->fresh()->bgg_import_token)->not->toBe($oldToken);
    Queue::assertPushed(ImportBggCollection::class, 1);
});

test('owned games are imported in one authenticated request and duplicate editions collapse', function () {
    $user = collectionImportUser();
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response(ownedCollectionXml(ownedGameXml().ownedGameXml().ownedGameXml(1, 'Wishlist game', '0'), 3))]);

    collectionImportJob($user)->handle(app(BoardGameGeek::class));

    $this->assertDatabaseCount('games', 1);
    $this->assertDatabaseCount('game_user', 1);
    $this->assertDatabaseHas('games', ['bgg_id' => 295947, 'name' => 'Cascadia', 'year_published' => 2021, 'min_players' => 1, 'max_players' => 4, 'playing_time' => 45]);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
    expect($user->fresh()->bgg_collection_synced_at->getTimestamp())->toBe(now()->getTimestamp());
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-token')
        && $request['username'] === 'boardgamer' && $request['own'] === 1 && $request['stats'] === 1);
    Http::assertSentCount(1);
});

test('refresh replaces ownership without modifying existing game details or other collections', function () {
    $user = collectionImportUser();
    $other = User::factory()->create();
    $old = Game::factory()->create();
    $kept = Game::factory()->create(['bgg_id' => 295947, 'name' => 'Original title', 'playing_time' => 60]);
    $user->collectionGames()->attach([$old->id, $kept->id]);
    $other->collectionGames()->attach($old);
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response(ownedCollectionXml(ownedGameXml()))]);

    collectionImportJob($user)->handle(app(BoardGameGeek::class));

    expect($user->fresh()->collectionGames->modelKeys())->toBe([$kept->id]);
    expect($other->fresh()->collectionGames->modelKeys())->toBe([$old->id]);
    expect($kept->fresh()->name)->toBe('Original title');
    expect($kept->fresh()->playing_time)->toBe(60);
    $this->assertModelExists($old);
});

test('valid empty collections remove ownership without deleting games', function () {
    $user = collectionImportUser();
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response('<items totalitems="0"/>')]);

    collectionImportJob($user)->handle(app(BoardGameGeek::class));

    $this->assertDatabaseCount('game_user', 0);
    $this->assertModelExists($game);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
});

test('queued BGG exports retry and keep the last successful collection', function () {
    $user = collectionImportUser(['bgg_collection_synced_at' => now()->subDay()]);
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response('Preparing', 202)]);
    $job = collectionImportJob($user);

    $job->handle(app(BoardGameGeek::class));

    $job->assertReleased(30);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Waiting);
    expect($user->fresh()->collectionGames->modelKeys())->toBe([$game->id]);
    expect($user->fresh()->bgg_collection_synced_at->getTimestamp())->toBe(now()->subDay()->getTimestamp());
});

test('a later retry completes a previously queued export', function () {
    $user = collectionImportUser();
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::sequence()->push('Preparing', 202)->push(ownedCollectionXml(ownedGameXml()))]);
    collectionImportJob($user)->handle(app(BoardGameGeek::class));
    $this->travel(30)->seconds();

    collectionImportJob($user)->handle(app(BoardGameGeek::class));

    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
    $this->assertDatabaseCount('game_user', 1);
    Http::assertSentCount(2);
});

test('failed exports retry without clearing ownership', function (int $status, string $body) {
    $user = collectionImportUser();
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response($body, $status)]);
    $job = collectionImportJob($user);

    $job->handle(app(BoardGameGeek::class));

    $job->assertReleased(30);
    expect($user->fresh()->collectionGames->modelKeys())->toBe([$game->id]);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Waiting);
})->with([
    'busy' => [503, 'Busy'], 'rate limited' => [429, 'Busy'], 'invalid XML' => [200, '<items>'],
    'truncated collection' => [200, '<items totalitems="5"/>'], 'missing total' => [200, '<items/>'],
    'missing ownership status' => [200, '<items totalitems="1"><item objecttype="thing" objectid="1" subtype="boardgame"><name>Bad data</name></item></items>'],
    'missing game name' => [200, '<items totalitems="1"><item objecttype="thing" objectid="1" subtype="boardgame"><status own="1"/></item></items>'],
    'external entity' => [200, '<!DOCTYPE items [<!ENTITY local SYSTEM "file:///etc/passwd">]><items totalitems="0">&local;</items>'],
]);

test('connection failures retry without exposing the token', function () {
    $user = collectionImportUser();
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::failedConnection()]);
    $job = collectionImportJob($user);

    $job->handle(app(BoardGameGeek::class));

    $job->assertReleased(30);
    expect($user->fresh()->bgg_collection_error)->toBe('BGG is temporarily unavailable. We will retry automatically.');
});

test('invalid BGG usernames fail with a useful message instead of retrying', function () {
    $user = collectionImportUser();
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response('<errors><error><message>Invalid username specified</message></error></errors>')]);
    $job = collectionImportJob($user);

    $job->handle(app(BoardGameGeek::class));

    $job->assertNotReleased();
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Failed);
    expect($user->fresh()->bgg_collection_error)->toContain('Check the username');
});

test('imports stop after the deadline and retain existing ownership', function () {
    $user = collectionImportUser();
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);
    $job = collectionImportJob($user);
    $this->travel(15)->minutes();

    $job->handle(app(BoardGameGeek::class));

    $job->assertNotReleased();
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Failed);
    expect($user->fresh()->collectionGames->modelKeys())->toBe([$game->id]);
});

test('unexpected worker failures leave a retryable status', function () {
    $user = collectionImportUser();

    collectionImportJob($user)->failed(new RuntimeException('worker error containing sensitive internals'));

    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Failed);
    expect($user->fresh()->bgg_collection_error)->not->toContain('sensitive internals');
});

test('obsolete results cannot attach games after a username changes during the request', function () {
    $user = collectionImportUser();
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => function () use ($user) {
        app(ManageBggCollection::class)->saveUsername($user, 'different-gamer');

        return Http::response(ownedCollectionXml(ownedGameXml()));
    }]);

    collectionImportJob($user)->handle(app(BoardGameGeek::class));

    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::NotImported);
    $this->assertDatabaseCount('game_user', 0);
    $this->assertDatabaseCount('games', 0);
});

test('completed and deleted accounts ignore duplicate deliveries', function () {
    $user = collectionImportUser(['bgg_collection_status' => BggCollectionStatus::Ready]);
    $job = collectionImportJob($user);

    $job->handle(app(BoardGameGeek::class));
    $job->failed();
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
    $user->delete();
    $job->handle(app(BoardGameGeek::class));

    $this->assertDatabaseCount('games', 0);
});

test('collections and filters only show the signed in users owned games', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $own = Game::factory()->create(['name' => 'Cascadia']);
    $private = Game::factory()->create(['name' => 'Private other collection']);
    $user->collectionGames()->attach($own);
    $other->collectionGames()->attach($private);

    $this->actingAs($user)->get(route('collection.index', ['user' => $other->id]))->assertOk()->assertSee('Cascadia')->assertDontSee($private->name);
    Livewire::test('pages::collection')->set('collectionSearch', 'Cascadia')->assertSee('Cascadia')->assertDontSee($private->name)
        ->set('collectionSearch', 'Private')->assertSee('No matching games')->assertDontSee($private->name);
});

test('owned games can be selected offline and added only once', function () {
    config(['services.bgg.token' => null]);
    $group = Group::factory()->create();
    $game = Game::factory()->create(['name' => 'Cascadia']);
    $group->owner->collectionGames()->attach($game);

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])->assertSee('Cascadia')
        ->call('addFromCollection', $game->id)->call('addFromCollection', $game->id)->assertHasNoErrors()->assertSet('value', [$game->id]);

    $this->assertDatabaseCount('game_game_night', 0);
});

test('picker cannot add games owned only by another user', function () {
    $group = Group::factory()->create();
    $other = User::factory()->create();
    $game = Game::factory()->create();
    $other->collectionGames()->attach($game);

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])->assertDontSee($game->name)
        ->call('addFromCollection', $game->id)->assertNotFound();
});

test('picker collection searches find games beyond the initial twenty results', function () {
    $group = Group::factory()->create();
    $games = Game::factory()->count(21)->sequence(fn ($sequence) => ['name' => sprintf('Game %02d', $sequence->index)])->create();
    $group->owner->collectionGames()->attach($games);

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])->assertDontSee('Game 20')
        ->set('collectionSearch', 'Game 20')->assertSee('Game 20')->assertDontSee('Game 00');
});

test('picker enforces the existing twenty game limit for owned games', function () {
    $group = Group::factory()->create();
    $games = Game::factory()->count(21)->create();
    $group->owner->collectionGames()->attach($games);

    Livewire::actingAs($group->owner)->test('game-picker', ['groupId' => $group->id])->set('value', $games->take(20)->modelKeys())
        ->call('addFromCollection', $games->last()->id)->assertHasErrors('collectionSearch')->assertSee('Choose up to 20 BGG games');
});

test('collection titles and usernames are escaped', function () {
    $user = User::factory()->create(['bgg_username' => '<script>username()</script>']);
    $game = Game::factory()->create(['name' => '<script>game()</script>']);
    $user->collectionGames()->attach($game);

    $this->actingAs($user)->get(route('collection.index'))->assertOk()->assertSee($game->name)->assertSee($user->bgg_username)
        ->assertDontSee($game->name, false)->assertDontSee($user->bgg_username, false);
});

test('large collections import across catalog batches', function () {
    $user = collectionImportUser();
    $items = '';
    for ($id = 1; $id <= 150; $id++) {
        $items .= ownedGameXml($id, 'Owned game '.$id);
    }
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response(ownedCollectionXml($items, 150))]);

    collectionImportJob($user)->handle(app(BoardGameGeek::class));

    $this->assertDatabaseCount('games', 150);
    $this->assertDatabaseCount('game_user', 150);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
    Http::assertSentCount(1);
});

test('expansions and games without optional metadata can be imported', function () {
    $user = collectionImportUser();
    $item = '<item objecttype="thing" objectid="42" subtype="boardgameexpansion"><name>My expansion</name><thumbnail>javascript:alert(1)</thumbnail><status own="1"/></item>';
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response(ownedCollectionXml($item))]);

    collectionImportJob($user)->handle(app(BoardGameGeek::class));

    $this->assertDatabaseHas('games', ['bgg_id' => 42, 'name' => 'My expansion', 'thumbnail_url' => null, 'playing_time' => null, 'min_players' => null]);
    $this->assertDatabaseCount('game_user', 1);
});

test('old jobs cannot overwrite a newer import for the same username', function () {
    $user = collectionImportUser(['bgg_collection_requested_at' => now()->subMinutes(16)]);
    $oldJob = collectionImportJob($user);
    Queue::fake([ImportBggCollection::class]);
    app(ManageBggCollection::class)->refresh($user, app(BoardGameGeek::class));
    $newToken = $user->fresh()->bgg_import_token;

    $oldJob->handle(app(BoardGameGeek::class));
    $oldJob->failed();

    expect($user->fresh()->bgg_import_token)->toBe($newToken);
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Queued);
    $this->assertDatabaseCount('games', 0);
    Queue::assertPushed(ImportBggCollection::class, 1);
});

test('filtering a paginated collection returns to the first page', function () {
    $user = User::factory()->create();
    $games = Game::factory()->count(25)->sequence(fn ($sequence) => ['name' => sprintf('Game %02d', $sequence->index)])->create();
    $user->collectionGames()->attach($games);
    $page = Livewire::actingAs($user)->test('pages::collection')->assertSee('Game 00')->assertDontSee('Game 24')->call('gotoPage', 2, 'collectionPage')->assertSee('Game 24');

    $page->set('collectionSearch', 'Game 00')->assertSee('Game 00')->assertDontSee('Game 24')->assertSet('paginators.collectionPage', 1);
});

test('successful collection responses are shared and cached for one hour', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::response(ownedCollectionXml(ownedGameXml()))]);
    $bgg = app(BoardGameGeek::class);

    $first = $bgg->collection(' BoardGamer ');
    expect($bgg->collection('boardgamer'))->toBe($first);
    Http::assertSentCount(1);
    $this->travel(61)->minutes();
    expect($bgg->collection('boardgamer'))->toBe($first);
    Http::assertSentCount(2);
});

test('empty collections are cached but unfinished exports are retried', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/collection*' => Http::sequence()->push('Preparing', 202)->push('<items totalitems="0"/>')]);
    $bgg = app(BoardGameGeek::class);

    expect($bgg->collection('boardgamer'))->toBeNull();
    $this->travel(30)->seconds();
    expect($bgg->collection('boardgamer'))->toBe([]);
    expect($bgg->collection('boardgamer'))->toBe([]);
    Http::assertSentCount(2);
});
