<?php

use App\Actions\ManageScorecardDesigns;
use App\Actions\ScorecardLayouts;
use App\Models\Scorecard;
use App\Models\ScorecardEntry;
use App\Models\User;
use Livewire\Livewire;

function compactSheetDefinition(): array
{
    $direct = app(ScorecardLayouts::class)->direct('Points');

    return [
        'version' => 2, 'name' => 'Mixed scoring', 'gameName' => 'Example game',
        'categories' => ['Printed points', 'Coins', 'Symbols', 'Fields'],
        'direction' => 'highest', 'tieLabel' => 'Remaining tokens', 'tieDirection' => 'highest',
        'rules' => [
            $direct,
            array_replace($direct, ['type' => 'count', 'inputs' => ['Coins'], 'divisor' => 3]),
            array_replace($direct, ['type' => 'sets', 'inputs' => ['Tablets', 'Compasses', 'Gears'], 'factor' => '7', 'squares' => true]),
            array_replace($direct, ['type' => 'threshold', 'inputs' => ['Fields'], 'thresholds' => [['minimum' => 0, 'points' => '-1'], ['minimum' => 5, 'points' => '3']]]),
        ],
    ];
}

test('partial previews score completed categories without treating unfinished set inputs as zero', function () {
    $definition = compactSheetDefinition();

    $preview = app(ScorecardLayouts::class)->previewScores($definition, ['-2.50', '7', '2', '1', '', '5']);

    expect($preview)->toBe(['scores' => ['-2.50', '2.00', null, '3.00'], 'total' => null, 'subtotal' => '2.50', 'completed' => 3, 'count' => 4]);
});

test('completed preview totals match the saved score calculation', function () {
    $definition = compactSheetDefinition();

    $preview = app(ScorecardLayouts::class)->previewScores($definition, ['-2.50', '7', '2', '1', '1', '5']);

    expect($preview)->toBe(['scores' => ['-2.50', '2.00', '13.00', '3.00'], 'total' => '15.50', 'subtotal' => '15.50', 'completed' => 4, 'count' => 4]);
});

test('zero is complete while invalid or missing values leave only their own categories unfinished', function (array $values, array $scores, string $subtotal, int $completed) {
    $definition = array_replace(app(ScorecardLayouts::class)->blank(), ['gameName' => 'Example', 'categories' => ['A', 'B', 'C']]);

    $preview = app(ScorecardLayouts::class)->previewScores($definition, $values);

    expect($preview['scores'])->toBe($scores);
    expect($preview['subtotal'])->toBe($subtotal);
    expect($preview['completed'])->toBe($completed);
    expect($preview['total'])->toBeNull();
})->with([
    'zero and blank' => [['0', '', ''], ['0.00', null, null], '0.00', 1],
    'invalid input' => [['bad', '-2', '5'], [null, '-2.00', '5.00'], '3.00', 2],
    'sparse input' => [[0 => '5', 2 => '4'], ['5.00', null, '4.00'], '9.00', 2],
]);

test('combined preview totals outside the supported score range are not presented as a valid total', function () {
    $rule = array_replace(app(ScorecardLayouts::class)->direct('Count'), ['type' => 'sets', 'inputs' => ['A', 'B', 'C'], 'factor' => '0', 'squares' => true]);
    $definition = array_replace(app(ScorecardLayouts::class)->blank(), ['gameName' => 'Example', 'categories' => ['First', 'Second'], 'rules' => [$rule, $rule]]);

    $preview = app(ScorecardLayouts::class)->previewScores($definition, array_fill(0, 6, '50000'));

    expect($preview['scores'])->toBe(['7500000000.00', '7500000000.00']);
    expect($preview['total'])->toBeNull();
    expect($preview['subtotal'])->toBeNull();
});

test('game sheet shows partial scoring and keeps a complete save mandatory', function () {
    $card = Scorecard::factory()->create(['definition' => compactSheetDefinition()]);
    $entry = ScorecardEntry::factory()->for($card)->create();

    $page = Livewire::actingAs($card->gameNight->host)->test('pages::scorecards.show', ['scorecard' => $card])
        ->call('editEntry', $entry->id)->set('scores', ['-2.50', '7', '2', '1', '', '5'])->set('tieValue', '1');

    expect($page->get('sheetPreview')['subtotal'])->toBe('2.50');
    $page->assertSee('3 / 4 categories complete')->assertSee('Category preview: -2.50')->assertSee('Symbols is incomplete')
        ->assertSee('Running subtotal')->call('saveEntry')->assertHasErrors('scores.4')->assertSet('editingEntryId', $entry->id);
    expect($entry->fresh()->scores)->toBeNull();
    $page->set('scores.4', '1')->call('saveEntry')->assertHasNoErrors();
    expect($entry->fresh()->scores)->toBe(['-2.50', '2.00', '13.00', '3.00']);
    expect($entry->fresh()->tie_value)->toBe(1);
});

test('builder sample uses the same grouped rule inputs and partial subtotal without saving a play', function () {
    $author = User::factory()->create();
    $definition = compactSheetDefinition();
    $template = app(ManageScorecardDesigns::class)->save($author, $definition, '', false);

    $page = Livewire::actingAs($author)->test('pages::scorecard-designs.edit', ['template' => $template])
        ->set('previewValues', ['-2.50', '7', '2', '1', '', '5']);

    expect($page->get('sheetPreview')['subtotal'])->toBe('2.50');
    $page->assertSee('3 / 4 categories complete')->assertSee('Symbols is incomplete')->assertSee('Tablets')->assertSee('Compasses')->assertSee('Gears')
        ->assertSee('Tie-breaker · not added to total');
    $this->assertDatabaseCount('game_plays', 0);
    $this->assertDatabaseCount('scorecard_templates', 1);
});

test('shared winners are identified without claiming final results before host finalization', function () {
    $card = Scorecard::factory()->create();
    ScorecardEntry::factory()->for($card)->create(['scores' => ['10.00'], 'inputs' => ['10.00']]);
    ScorecardEntry::factory()->for($card)->create(['user_id' => User::factory(), 'scores' => ['10.00'], 'inputs' => ['10.00']]);

    $page = Livewire::actingAs($card->gameNight->host)->test('pages::scorecards.show', ['scorecard' => $card])
        ->assertSee('Projected shared victory')->assertDontSee('Recorded results');

    expect($card->fresh()->finalized_at)->toBeNull();
    $page->call('finalize')->assertSee('Shared victory')->assertDontSee('Projected shared victory')->assertSee('Recorded results');
    $this->assertDatabaseCount('game_plays', 1);
});
