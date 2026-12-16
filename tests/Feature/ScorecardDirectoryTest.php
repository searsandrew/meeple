<?php

use App\Actions\BrowseScorecardDirectory;
use App\Actions\ManageScorecardDesigns;
use App\Actions\ManageScorecards;
use App\Actions\ScorecardLayouts;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\ScorecardTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
});

test('directory groups capitalization and whitespace variants and shows cached box art without API requests', function () {
    $game = Game::factory()->create(['name' => '7 Wonders', 'thumbnail_url' => 'https://example.test/7-wonders.jpg']);
    $first = ScorecardTemplate::factory()->create(['game_name' => '7 Wonders', 'name' => 'Base edition', 'published_at' => now()]);
    ScorecardTemplate::factory()->create(['game_name' => '  7   WONDERS ', 'name' => 'House rules', 'published_at' => now()]);
    ScorecardTemplate::factory()->create(['game_name' => '7 Wonders Duel', 'published_at' => now()]);
    $reader = User::factory()->create();

    $page = Livewire::actingAs($reader)->test('pages::scorecard-designs.index');

    expect($page->get('games')->total())->toBe(2);
    $page->assertSee($game->thumbnail_url)->assertSee('2 variants')->assertDontSee('Base edition');
    Livewire::test('pages::scorecard-designs.game', ['gameKey' => $first->game_key])
        ->assertSee('Base edition')->assertSee('House rules')->assertSee($first->author->name)->assertDontSee('7 Wonders Duel');
    Http::assertNothingSent();
});

test('directory paginates games rather than individual variants', function () {
    ScorecardTemplate::factory()->count(16)->create(['game_name' => 'Wingspan', 'published_at' => now()]);
    ScorecardTemplate::factory()->create(['game_name' => 'Cascadia', 'published_at' => now()]);

    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.index');

    expect($page->get('games')->total())->toBe(2);
    $page->assertSee('16 variants')->assertSee('Cascadia');
});

test('hiding and restoring a variant is personal and retains direct access', function () {
    $design = ScorecardTemplate::factory()->create(['published_at' => now(), 'name' => 'Unwanted edition']);
    $reader = User::factory()->create();
    $other = User::factory()->create();

    $page = Livewire::actingAs($reader)->test('pages::scorecard-designs.game', ['gameKey' => $design->game_key])
        ->call('setHidden', $design->id, true)->assertDontSee('Unwanted edition');

    $this->assertDatabaseHas('hidden_scorecard_templates', ['user_id' => $reader->id, 'scorecard_template_id' => $design->id]);
    expect(app(BrowseScorecardDirectory::class)->query($other)->pluck('id')->all())->toBe([$design->id]);
    $this->get(route('scorecard-designs.show', $design))->assertOk();
    $page->set('filter', 'hidden')->assertSee('Unwanted edition')->call('setHidden', $design->id, false)->assertDontSee('Unwanted edition');
    $this->assertDatabaseMissing('hidden_scorecard_templates', ['user_id' => $reader->id, 'scorecard_template_id' => $design->id]);
    $page->set('filter', 'published')->assertSee('Unwanted edition');
});

test('forged hide requests cannot access another users private design', function () {
    $public = ScorecardTemplate::factory()->create(['published_at' => now()]);
    $private = ScorecardTemplate::factory()->create();
    $reader = User::factory()->create();

    Livewire::actingAs($reader)->test('pages::scorecard-designs.game', ['gameKey' => $public->game_key])
        ->call('setHidden', $private->id, true)->assertNotFound();

    $this->assertDatabaseCount('hidden_scorecard_templates', 0);
});

test('group directory entries are visible only to accepted members and owners', function () {
    $design = ScorecardTemplate::factory()->create(['name' => 'Group edition']);
    $member = User::factory()->create();
    $pending = User::factory()->create();
    $design->group->memberships()->create(['user_id' => $member->id, 'accepted_at' => now()]);
    $design->group->memberships()->create(['user_id' => $pending->id]);

    expect(app(BrowseScorecardDirectory::class)->query($member)->pluck('id')->all())->toBe([$design->id]);
    expect(app(BrowseScorecardDirectory::class)->query($design->author)->pluck('id')->all())->toBe([$design->id]);
    expect(app(BrowseScorecardDirectory::class)->query($pending)->count())->toBe(0);
});

test('game selection shows existing visible designs without fetching BGG', function () {
    $game = Game::factory()->create(['name' => 'Cascadia']);
    $design = ScorecardTemplate::factory()->create(['game_name' => 'Cascadia', 'name' => 'Wildlife scoring', 'published_at' => now()]);
    ScorecardTemplate::factory()->create(['game_name' => 'Cascadia', 'name' => 'Secret scoring']);

    Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.choose-game')
        ->call('chooseGame', $game->id)->assertSet('selectedName', 'Cascadia')
        ->assertSee('Wildlife scoring')->assertDontSee('Secret scoring')->assertSee('Create my own variant');

    Http::assertNothingSent();
});

test('manual game selection finds normalized matches and excludes personally hidden designs', function () {
    $design = ScorecardTemplate::factory()->create(['game_name' => 'Cascadia', 'name' => 'Hidden wildlife edition', 'published_at' => now()]);
    $reader = User::factory()->create();
    app(ManageScorecardDesigns::class)->setHidden($design, $reader, true);

    $page = Livewire::actingAs($reader)->test('pages::scorecard-designs.choose-game')->set('search', '  cascadia  ')->call('chooseManual');

    $page->assertSet('selectedName', 'cascadia')->assertDontSee('Hidden wildlife edition');
    expect($page->get('existingCount'))->toBe(0);
    Http::assertNothingSent();
});

test('game selection rejects another users unshared manual game', function () {
    $game = Game::factory()->create(['bgg_id' => null, 'owner_id' => User::factory()]);

    Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.choose-game')
        ->call('chooseGame', $game->id)->assertNotFound();
});

test('saving and copying selected games preserves canonical grouping and box art', function () {
    $author = User::factory()->create();
    $game = Game::factory()->create(['name' => 'Wingspan']);
    $definition = array_replace(app(ScorecardLayouts::class)->blank(), ['name' => 'European expansion', 'gameName' => 'Wrong supplied name']);

    $design = app(ManageScorecardDesigns::class)->save($author, $definition, '', true, gameId: $game->id);
    $copy = app(ManageScorecardDesigns::class)->copy($design, User::factory()->create());

    expect($design->game_name)->toBe('Wingspan');
    expect($copy->game_id)->toBe($game->id);
    expect($copy->game_key)->toBe($design->game_key);
    expect($copy->published_at)->toBeNull();
    $this->assertDatabaseHas('scorecard_templates', ['id' => $design->id, 'game_id' => $game->id, 'game_name' => 'Wingspan']);
});

test('hiding a design excludes it from new sheets but preserves existing session sheets', function () {
    $design = ScorecardTemplate::factory()->create(['published_at' => now()]);
    $night = GameNight::factory()->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->addHour()]);
    $card = app(ManageScorecards::class)->create($night, $night->host, 'saved:'.$design->id, [$night->host_id], now()->subHour()->timezone($night->timezone)->format('Y-m-d\TH:i'));

    app(ManageScorecardDesigns::class)->setHidden($design, $night->host, true);

    $page = Livewire::actingAs($night->host)->test('game-night-scorecards', ['gameNight' => $night]);
    expect($page->get('templates')->modelKeys())->not->toContain($design->id);
    $this->get(route('scorecards.show', $card))->assertOk();
    $this->assertModelExists($card);
});

test('game first editor preselects the saved game and rejects unavailable game links', function () {
    $game = Game::factory()->create(['name' => '7 Wonders']);
    $private = Game::factory()->create(['bgg_id' => null, 'owner_id' => User::factory()]);
    $reader = User::factory()->create();

    $this->actingAs($reader)->get(route('scorecard-designs.build', ['game' => $game->id]))->assertOk()->assertSee('7 Wonders');
    $this->get(route('scorecard-designs.build', ['game' => $private->id]))->assertNotFound();
    $this->get(route('scorecard-designs.build'))->assertOk()->assertSee('Choose your game first');
    Http::assertNothingSent();
});

test('variant comparison shows rating averages and comment counts', function () {
    $design = ScorecardTemplate::factory()->create(['published_at' => now(), 'name' => 'Second edition']);
    $first = User::factory()->create();
    $second = User::factory()->create();
    app(ManageScorecardDesigns::class)->rate($design, $first, 4);
    app(ManageScorecardDesigns::class)->rate($design, $second, 5);
    app(ManageScorecardDesigns::class)->comment($design, $first, 'Great for our table');

    Livewire::actingAs($second)->test('pages::scorecard-designs.game', ['gameKey' => $design->game_key])
        ->assertSee('4.5 / 5')->assertSee('1 comments on Second edition');
});

test('unconfigured BGG search gives a visible error and preserves manual selection', function () {
    config(['services.bgg.token' => null]);

    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.choose-game')
        ->set('search', 'Cascadia')->call('searchBgg')->assertHasErrors('bgg');

    $page->call('chooseManual')->assertSet('selectedName', 'Cascadia')->assertSee('Create my own variant');
    Http::assertNothingSent();
});
