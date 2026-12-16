<?php

use App\Actions\ManageScorecardDesigns;
use App\Actions\ManageScorecards;
use App\Actions\ScorecardLayouts;
use App\Models\GameNight;
use App\Models\ScorecardTemplate;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->travelTo('2026-12-10 20:00:00');
    Cache::flush();
});

function scoringRule(string $type = 'points', array $overrides = []): array
{
    return array_replace(['type' => $type, 'inputs' => ['Value'], 'factor' => '1', 'divisor' => 1, 'thresholds' => [], 'squares' => false], $overrides);
}

function scoringDesign(array $rules = [], array $overrides = []): array
{
    $rules = $rules ?: ['Points' => scoringRule()];

    return array_replace(['version' => 2, 'name' => 'Cascadia scoring', 'gameName' => 'Cascadia', 'categories' => array_keys($rules), 'rules' => array_values($rules), 'direction' => 'highest', 'tieLabel' => '', 'tieDirection' => 'highest'], $overrides);
}

function publishedDesign(array $definition = []): ScorecardTemplate
{
    return app(ManageScorecardDesigns::class)->save(User::factory()->create(), $definition ?: scoringDesign(), 'Community scoring instructions', true);
}

test('Wingspan counts and printed points calculate through reusable JSON rules', function () {
    $rules = [];
    foreach (['Birds', 'Bonus cards', 'Round goals'] as $label) {
        $rules[$label] = scoringRule(overrides: ['inputs' => [$label]]);
    }
    foreach (['Eggs', 'Cached food', 'Tucked cards'] as $label) {
        $rules[$label] = scoringRule('count', ['inputs' => [$label]]);
    }
    $definition = app(ScorecardLayouts::class)->validate(scoringDesign($rules, ['gameName' => 'Wingspan']));

    $scores = app(ScorecardLayouts::class)->score($definition, ['40', '8', '9', '6', '2', '3']);

    expect($scores)->toBe(['40.00', '8.00', '9.00', '6.00', '2.00', '3.00']);
});

test('7 Wonders combines complete coin groups signed points and squared symbol sets', function () {
    $definition = scoringDesign([
        'Treasury' => scoringRule('count', ['inputs' => ['Coins'], 'divisor' => 3]),
        'Military' => scoringRule(overrides: ['inputs' => ['Conflict points']]),
        'Civilian cards' => scoringRule(overrides: ['inputs' => ['Blue points']]),
        'Science' => scoringRule('sets', ['inputs' => ['Tablets', 'Compasses', 'Gears'], 'factor' => '7', 'squares' => true]),
    ], ['gameName' => '7 Wonders']);
    $definition = app(ScorecardLayouts::class)->validate($definition);

    expect(app(ScorecardLayouts::class)->score($definition, ['8', '-3', '10', '3', '2', '1']))->toBe(['2.00', '-3.00', '10.00', '21.00']);
});

test('Agricola thresholds capped points and penalties work without game specific code', function () {
    $tables = [
        'Fields' => [0 => -1, 2 => 1, 3 => 2, 4 => 3, 5 => 4],
        'Pastures' => [0 => -1, 1 => 1, 2 => 2, 3 => 3, 4 => 4],
        'Grain' => [0 => -1, 1 => 1, 4 => 2, 6 => 3, 8 => 4],
        'Vegetables' => [0 => -1, 1 => 1, 2 => 2, 3 => 3, 4 => 4],
        'Sheep' => [0 => -1, 1 => 1, 4 => 2, 6 => 3, 8 => 4],
        'Boar' => [0 => -1, 1 => 1, 3 => 2, 5 => 3, 7 => 4],
        'Cattle' => [0 => -1, 1 => 1, 2 => 2, 4 => 3, 6 => 4],
    ];
    $rules = [];
    foreach ($tables as $label => $table) {
        $rules[$label] = scoringRule('threshold', ['inputs' => [$label], 'thresholds' => array_map(fn (int $minimum, int $points) => ['minimum' => $minimum, 'points' => (string) $points], array_keys($table), array_values($table))]);
    }
    foreach (['Unused spaces' => '-1', 'Fenced stables' => '1', 'Clay rooms' => '1', 'Stone rooms' => '2', 'Family members' => '3', 'Begging cards' => '-3'] as $label => $factor) {
        $rules[$label] = scoringRule('count', ['inputs' => [$label], 'factor' => $factor]);
    }
    $rules['Improvements'] = scoringRule(overrides: ['inputs' => ['Printed points']]);
    $rules['Bonuses'] = scoringRule(overrides: ['inputs' => ['Bonus points']]);
    $definition = app(ScorecardLayouts::class)->validate(scoringDesign($rules, ['gameName' => 'Agricola']));

    $scores = app(ScorecardLayouts::class)->score($definition, ['4', '2', '7', '2', '4', '3', '1', '2', '3', '2', '0', '5', '1', '4', '2']);

    expect($scores)->toBe(['3.00', '2.00', '3.00', '2.00', '2.00', '2.00', '1.00', '-2.00', '3.00', '2.00', '0.00', '15.00', '-3.00', '4.00', '2.00']);
    expect(app(ScorecardLayouts::class)->score($definition, array_fill(0, 15, '0'))[0])->toBe('-1.00');
    expect(app(ScorecardLayouts::class)->score($definition, array_fill(0, 15, '20'))[0])->toBe('4.00');
});

test('fractional conversions penalties and complete sets use exact decimal points', function () {
    $definition = app(ScorecardLayouts::class)->validate(scoringDesign([
        'Penalty' => scoringRule('count', ['inputs' => ['Mistakes'], 'factor' => '-0.10']),
        'Sets' => scoringRule('sets', ['inputs' => ['Red', 'Green', 'Blue'], 'factor' => '0.20']),
    ]));

    expect(app(ScorecardLayouts::class)->score($definition, ['3', '4', '2', '3']))->toBe(['-0.30', '0.40']);
});

test('unsafe or malformed JSON scoring rules are rejected', function (array $overrides) {
    $rule = scoringRule('threshold', ['thresholds' => [['minimum' => 0, 'points' => '-1'], ['minimum' => 2, 'points' => '4']]]);
    $definition = scoringDesign(['Points' => array_replace($rule, $overrides)]);

    expect(fn () => app(ScorecardLayouts::class)->validate($definition))->toThrow(ValidationException::class);
})->with([
    'unknown operation' => [['type' => 'eval']], 'unexpected code' => [['code' => 'phpinfo()']],
    'zero divisor' => [['divisor' => 0]], 'unbounded multiplier' => [['factor' => '99999']],
    'missing zero threshold' => [['thresholds' => [['minimum' => 1, 'points' => '2']]]],
    'duplicate thresholds' => [['thresholds' => [['minimum' => 0, 'points' => '1'], ['minimum' => 0, 'points' => '2']]]],
    'unordered thresholds' => [['thresholds' => [['minimum' => 0, 'points' => '1'], ['minimum' => 4, 'points' => '2'], ['minimum' => 2, 'points' => '3']]]],
    'multiple nonset inputs' => [['inputs' => ['One', 'Two']]],
]);

test('rules cannot be missing mismatched or from an unknown schema version', function (array $overrides) {
    expect(fn () => app(ScorecardLayouts::class)->validate(array_replace(scoringDesign(), $overrides)))->toThrow(ValidationException::class);
})->with([[['rules' => []]], [['version' => 99]], [['categories' => ['One', 'Two']]], [['rules' => null]]]);

test('count inputs reject fractions negative counts and scientific notation', function (string $value) {
    $definition = scoringDesign(['Count' => scoringRule('count')]);

    expect(fn () => app(ScorecardLayouts::class)->score($definition, [$value]))->toThrow(ValidationException::class);
})->with(['-1', '1.5', '1e3', '1000001', '', '0.00']);

test('calculated totals must fit stored play score precision', function () {
    $definition = scoringDesign(['Squares' => scoringRule('sets', ['inputs' => ['Count'], 'squares' => true])]);

    expect(fn () => app(ScorecardLayouts::class)->score($definition, ['1000000']))->toThrow(ValidationException::class, 'supported score range');
});

test('any registered player can create a private design before joining a group', function () {
    $author = User::factory()->create();

    Livewire::actingAs($author)->test('pages::scorecard-designs.edit')->set('name', 'My Cascadia card')->set('gameName', 'Cascadia')
        ->set('rows.0.label', 'Wildlife points')->set('description', 'Choose your wildlife card scores.')
        ->call('save')->assertHasNoErrors()->assertRedirect(route('scorecard-designs.show', ScorecardTemplate::query()->sole()));

    $design = ScorecardTemplate::query()->sole();
    expect($design->user_id)->toBe($author->id);
    expect($design->group_id)->toBeNull();
    expect($design->published_at)->toBeNull();
    expect($design->definition['version'])->toBe(2);
    $this->assertDatabaseCount('groups', 0);
});

test('published designs appear across groups while private designs stay hidden', function () {
    $published = publishedDesign();
    $private = ScorecardTemplate::factory()->create(['name' => 'Unshared secret scoring']);
    $reader = User::factory()->create();

    Livewire::actingAs($reader)->test('pages::scorecard-designs.index')->assertSee($published->game_name)->assertDontSee($private->name);
    Livewire::test('pages::scorecard-designs.game', ['gameKey' => $published->game_key])->assertSee($published->name)->assertDontSee($private->name);
    $this->get(route('scorecard-designs.show', $published))->assertOk();
    $this->get(route('scorecard-designs.show', $private))->assertNotFound();
    $this->get(route('scorecard-designs.edit', $private))->assertNotFound();
    $this->get(route('scorecard-designs.edit', $published))->assertForbidden();
    expect(Gate::forUser($reader)->allows('update', $published))->toBeFalse();
});

test('directory filters by game and includes my private drafts', function () {
    $author = User::factory()->create();
    $mine = app(ManageScorecardDesigns::class)->save($author, scoringDesign(), '', false);
    publishedDesign(scoringDesign(overrides: ['name' => 'Another design', 'gameName' => 'Another game']));

    Livewire::actingAs($author)->test('pages::scorecard-designs.index')->set('filter', 'mine')->assertSee($mine->game_name)->assertDontSee('Another game');
    Livewire::test('pages::scorecard-designs.index')->set('search', 'Cascadia')->assertDontSee('Another design')->assertDontSee($mine->name);
});

test('directory and designer routes require verified registration', function (string $route) {
    $this->get(route($route))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route($route))->assertRedirect(route('verification.notice'));
})->with(['scorecard-designs.index', 'scorecard-designs.create']);

test('shared design can be used unchanged by the host of another group', function () {
    $design = publishedDesign(scoringDesign(['Eggs' => scoringRule('count', ['factor' => '2'])]));
    $night = GameNight::factory()->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->addHour()]);

    $card = app(ManageScorecards::class)->create($night, $night->host, 'saved:'.$design->id, [$night->host_id], now()->subHour()->timezone($night->timezone)->format('Y-m-d\TH:i'));
    $entry = $card->entries()->sole();
    Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $entry->id)->set('scores', ['5'])->call('saveEntry')
        ->assertHasNoErrors()->assertSee('Total: 10.00')->call('finalize')->assertHasNoErrors();

    expect($entry->fresh()->inputs)->toBe(['5']);
    expect($entry->fresh()->scores)->toBe(['10.00']);
    expect($card->fresh()->gamePlay->participants->sole()->score)->toBe('10.00');
});

test('editing a design preserves snapshots and reopening accepts the saved raw counts', function () {
    $design = publishedDesign(scoringDesign(['Eggs' => scoringRule('count', ['factor' => '2'])]));
    $night = GameNight::factory()->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->addHour()]);
    $card = app(ManageScorecards::class)->create($night, $night->host, 'saved:'.$design->id, [$night->host_id], now()->subHour()->timezone($night->timezone)->format('Y-m-d\TH:i'));
    $original = $card->definition;
    $entry = $card->entries()->sole();
    app(ManageScorecardDesigns::class)->save($design->author, scoringDesign(['New category' => scoringRule()]), '', false, $design, $design->revision);

    Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $entry->id)->set('scores', ['3'])->call('saveEntry')->assertHasNoErrors()
        ->call('editEntry', $entry->id)->assertSet('scores', ['3'])->call('saveEntry')->assertHasNoErrors()->assertSee('Total: 6.00');

    expect($card->fresh()->definition)->toBe($original);
});

test('copies belong to the copier start private and retain provenance without sharing edits or reviews', function () {
    $source = publishedDesign();
    $copier = User::factory()->create();
    app(ManageScorecardDesigns::class)->rate($source, $copier, 5);
    app(ManageScorecardDesigns::class)->comment($source, $copier, 'Works well');

    Livewire::actingAs($copier)->test('pages::scorecard-designs.show', ['template' => $source])->call('copyDesign')->assertRedirect();
    $copy = ScorecardTemplate::query()->where('source_id', $source->id)->sole();
    app(ManageScorecardDesigns::class)->save($copier, scoringDesign(overrides: ['name' => 'House rules']), '', true, $copy, 1);

    expect($copy->user_id)->toBe($copier->id);
    expect($copy->group_id)->toBeNull();
    expect($copy->published_at)->toBeNull();
    expect($copy->ratings()->count())->toBe(0);
    expect($copy->comments()->count())->toBe(0);
    expect($source->fresh()->name)->toBe('Cascadia scoring');
    expect($copy->fresh()->name)->toBe('House rules');
});

test('source names are hidden when a copied design source becomes private', function () {
    $source = publishedDesign(scoringDesign(overrides: ['name' => 'Secret original design']));
    $copier = User::factory()->create();
    $copy = app(ManageScorecardDesigns::class)->copy($source, $copier);
    app(ManageScorecardDesigns::class)->save($copier, scoringDesign(), '', true, $copy, 1);
    $source->published_at = null;
    $source->save();

    $this->actingAs(User::factory()->create())->get(route('scorecard-designs.show', $copy))->assertOk()->assertDontSee('Secret original design')->assertSee('Based on another');
});

test('private designs cannot be copied used rated or commented on by outsiders', function () {
    $design = ScorecardTemplate::factory()->create();
    $outsider = User::factory()->create();
    $action = app(ManageScorecardDesigns::class);

    expect(fn () => $action->copy($design, $outsider))->toThrow(AuthorizationException::class);
    expect(fn () => $action->rate($design, $outsider, 4))->toThrow(AuthorizationException::class);
    expect(fn () => $action->comment($design, $outsider, 'No access'))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('scorecard_ratings', 0);
    $this->assertDatabaseCount('scorecard_comments', 0);
});

test('stale design edits and nonowner saves cannot overwrite a design', function () {
    $design = publishedDesign();
    $action = app(ManageScorecardDesigns::class);
    $action->save($design->author, scoringDesign(overrides: ['name' => 'Updated']), '', true, $design, 1);

    expect(fn () => $action->save($design->author, scoringDesign(), '', true, $design, 1))->toThrow(ValidationException::class, 'design changed');
    expect(fn () => $action->save(User::factory()->create(), scoringDesign(), '', true, $design, 2))->toThrow(AuthorizationException::class);
    expect($design->fresh()->name)->toBe('Updated');
});

test('players can update their one rating and authors cannot rate their own designs', function () {
    $design = publishedDesign();
    $reader = User::factory()->create();

    Livewire::actingAs($reader)->test('pages::scorecard-designs.show', ['template' => $design])->set('rating', '5')->call('rate')->assertHasNoErrors()
        ->set('rating', '3')->call('rate')->assertHasNoErrors()->assertSee('3.0 / 5 (1 ratings)');
    Livewire::actingAs($design->author)->test('pages::scorecard-designs.show', ['template' => $design])->set('rating', 5)->call('rate')->assertForbidden();

    $this->assertDatabaseCount('scorecard_ratings', 1);
    $this->assertDatabaseHas('scorecard_ratings', ['user_id' => $reader->id, 'rating' => 3]);
});

test('invalid ratings comments and descriptions fail with visible errors', function () {
    $design = publishedDesign();
    $reader = User::factory()->create();

    Livewire::actingAs($reader)->test('pages::scorecard-designs.show', ['template' => $design])->set('rating', 6)->call('rate')->assertHasErrors('rating')
        ->set('body', ' ')->call('comment')->assertHasErrors('body')->set('body', str_repeat('x', 2001))->call('comment')->assertHasErrors('body');
    expect(fn () => app(ManageScorecardDesigns::class)->save($reader, scoringDesign(), str_repeat('x', 3001), true))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('scorecard_ratings', 0);
    $this->assertDatabaseCount('scorecard_comments', 0);
});

test('comments are escaped removable only by their author and scoped to a design', function () {
    $design = publishedDesign(scoringDesign(overrides: ['name' => '<script>design()</script>']));
    $reader = User::factory()->create(['name' => '<script>author()</script>']);
    $page = Livewire::actingAs($reader)->test('pages::scorecard-designs.show', ['template' => $design])->set('body', '<script>comment()</script>')->call('comment')->assertHasNoErrors();
    $comment = $design->comments()->sole();
    $this->get(route('scorecard-designs.show', $design))->assertOk()->assertDontSee('<script>comment()</script>', false)->assertSee('&lt;script&gt;comment()', false)
        ->assertDontSee('<script>design()</script>', false)->assertDontSee('<script>author()</script>', false);
    expect(fn () => app(ManageScorecardDesigns::class)->removeComment($design, $design->author, $comment->id))->toThrow(HttpException::class);
    $other = publishedDesign();
    expect(fn () => app(ManageScorecardDesigns::class)->removeComment($other, $reader, $comment->id))->toThrow(ModelNotFoundException::class);

    $page->call('removeComment', $comment->id)->assertHasNoErrors();
    $this->assertModelMissing($comment);
});

test('designer validates previews and saves threshold and set parameters as JSON', function () {
    $author = User::factory()->create();
    $page = Livewire::actingAs($author)->test('pages::scorecard-designs.edit')->set('name', 'Symbols')->set('gameName', 'My game')
        ->set('rows.0.label', 'Science')->set('rows.0.type', 'sets')->set('rows.0.inputsText', "A\nB\nC")->set('rows.0.factor', '7')->set('rows.0.squares', true)
        ->set('previewValues', ['3', '2', '1'])->call('preview')->assertHasNoErrors()->assertSet('previewScores', ['21.00'])
        ->call('addCategory')->set('rows.1.label', 'Fields')->set('rows.1.type', 'threshold')->set('rows.1.thresholdText', "0: -1\n2: 1\n5: 4")
        ->set('publish', true)->call('save')->assertHasNoErrors();

    $design = ScorecardTemplate::query()->sole();
    expect($design->definition['rules'][0]['squares'])->toBeTrue();
    expect($design->definition['rules'][1]['thresholds'])->toBe([['minimum' => 0, 'points' => '-1'], ['minimum' => 2, 'points' => '1'], ['minimum' => 5, 'points' => '4']]);
    expect($design->published_at)->not->toBeNull();
    $this->get(route('scorecard-designs.edit', $design))->assertOk();
});

test('invalid authoring fields do not publish incomplete rules', function () {
    Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')->set('name', 'Fields')->set('gameName', 'Farm')
        ->set('rows.0.label', 'Fields')->set('rows.0.type', 'threshold')->set('rows.0.thresholdText', 'bad table')->call('save')->assertHasErrors('rows.0.thresholdText');

    $this->assertDatabaseCount('scorecard_templates', 0);
});

test('published designs survive group and author deletion and keep existing copies', function () {
    $design = ScorecardTemplate::factory()->create(['published_at' => now()]);
    $copy = app(ManageScorecardDesigns::class)->copy($design, User::factory()->create());
    $design->author->delete();

    expect($design->fresh()->user_id)->toBeNull();
    expect($design->fresh()->group_id)->toBeNull();
    expect($copy->fresh()->source_id)->toBe($design->id);
    $this->actingAs($copy->author)->get(route('scorecard-designs.show', $design))->assertOk()->assertSee('Deleted account');
});

test('input labels can repeat across categories but not within a matching set', function () {
    $layouts = app(ScorecardLayouts::class);
    $definition = $layouts->validate(scoringDesign(['First' => scoringRule(), 'Second' => scoringRule()]));

    expect($layouts->score($definition, ['2', '3']))->toBe(['2.00', '3.00']);
    expect(fn () => $layouts->validate(scoringDesign(['Sets' => scoringRule('sets', ['inputs' => ['Red', ' red ']])])))
        ->toThrow(ValidationException::class, 'unique input labels');
});

test('unpublished designs disappear from selection for another group', function () {
    $design = publishedDesign();
    $night = GameNight::factory()->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->addHour()]);
    $page = Livewire::actingAs($night->host)->test('game-night-scorecards', ['gameNight' => $night])->assertSee($design->name)->set('layout', 'saved:'.$design->id);
    app(ManageScorecardDesigns::class)->save($design->author, $design->definition, '', false, $design, $design->revision);

    $page->call('start')->assertNotFound();
    $this->assertDatabaseCount('scorecards', 0);
});

test('live designer preview recalculates count rules without saving a design', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')
        ->set('rows.0.label', 'Coins')->set('rows.0.type', 'count')->set('rows.0.divisor', 3)->set('previewValues', ['8']);

    expect($page->instance()->livePreview['total'])->toBe('2.00');
    $page->set('rows.0.factor', '-2');
    expect($page->instance()->livePreview['total'])->toBe('-4.00');
    $page->set('previewValues', ['9']);
    expect($page->instance()->livePreview['total'])->toBe('-6.00');
    $this->assertDatabaseCount('scorecard_templates', 0);
});

test('reordering categories keeps sample inputs attached to the matching rules and saves that order', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')->set('name', 'Symbols and points')->set('gameName', 'Example game')
        ->set('rows.0.label', 'Symbols')->set('rows.0.type', 'sets')->set('rows.0.inputsText', "A\nB\nC")->set('rows.0.factor', '7')
        ->call('addCategory')->set('rows.1.label', 'Points')->set('previewValues', ['3', '2', '1', '5']);

    $page->call('moveCategory', 1, -1)->assertSet('rows.0.label', 'Points')->assertSet('rows.1.label', 'Symbols')->assertSet('previewValues', ['5', '3', '2', '1']);
    expect($page->instance()->livePreview['scores'])->toBe(['5.00', '7.00']);
    $page->call('save')->assertHasNoErrors();
    expect(ScorecardTemplate::query()->sole()->definition['categories'])->toBe(['Points', 'Symbols']);
});

test('changing input structure clears sample values instead of applying them to different inputs', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')->set('rows.0.label', 'Points')->set('previewValues', ['4']);

    $page->set('rows.0.type', 'sets')->assertSet('previewValues', [])->set('rows.0.inputsText', "A\nB")->set('previewValues', ['1', '2'])
        ->set('rows.0.inputsText', "A\nB\nC")->assertSet('previewValues', []);

    expect($page->instance()->livePreview['total'])->toBeNull();
});

test('invalid live previews do not hide save validation errors or publish a design', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')->set('name', 'Fields')->set('gameName', 'Farm')
        ->set('rows.0.label', 'Fields')->set('rows.0.type', 'threshold')->set('rows.0.thresholdText', 'invalid');

    expect($page->instance()->livePreview['total'])->toBeNull();
    $page->set('publish', true)->call('save')->assertHasErrors('rows.0.thresholdText');
    $page->set('rows.0.thresholdText', "0: -1\n2: 1\n5: 4")->set('previewValues', ['6']);
    expect($page->instance()->livePreview['total'])->toBe('4.00');
    $this->assertDatabaseCount('scorecard_templates', 0);
});

test('category controls keep one category and ignore moves past the ends', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')->set('rows.0.label', 'Points');

    $page->call('removeCategory', 0)->assertCount('rows', 1)->call('moveCategory', 0, -1)->assertSet('rows.0.label', 'Points')
        ->call('moveCategory', 0, 1)->assertCount('rows', 1);
});

test('directory sample scoring uses reusable rules without creating a sheet or changing the design', function () {
    $design = publishedDesign(scoringDesign([
        'Coins' => scoringRule('count', ['inputs' => ['Coin count'], 'divisor' => 3]),
        'Fields' => scoringRule('threshold', ['inputs' => ['Field count'], 'thresholds' => [['minimum' => 0, 'points' => '-1'], ['minimum' => 5, 'points' => '4']]]),
        'Penalties' => scoringRule(overrides: ['inputs' => ['Penalty points']]),
    ]));
    $definition = $design->definition;

    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.show', ['template' => $design])->set('sampleValues', ['8', '6', '-2.50']);

    expect($page->instance()->sampleResult)->toBe(['scores' => ['2.00', '4.00', '-2.50'], 'total' => '3.50']);
    expect($design->fresh()->definition)->toBe($definition);
    $this->assertDatabaseCount('scorecards', 0);
    $this->assertDatabaseCount('game_plays', 0);
});

test('invalid sample values clear the preview and a corrected value recalculates it', function () {
    $design = publishedDesign();
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.show', ['template' => $design]);

    $page->set('sampleValues', ['bad']);
    expect($page->instance()->sampleResult)->toBeNull();
    $page->set('sampleValues', ['0']);
    expect($page->instance()->sampleResult['total'])->toBe('0.00');
});

test('an open sample calculator loses access when its design becomes private', function () {
    $design = publishedDesign();
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.show', ['template' => $design]);
    $design->published_at = null;
    $design->save();

    $page->set('sampleValues', ['5'])->assertNotFound();
});

test('edition notes remain escaped on directory cards', function () {
    $design = publishedDesign();
    $design->description = '<script>edition()</script>';
    $design->save();

    $this->actingAs(User::factory()->create())->get(route('scorecard-designs.game', ['gameKey' => $design->game_key]))->assertOk()
        ->assertSee('&lt;script&gt;edition()', false)->assertDontSee('<script>edition()</script>', false);
});
