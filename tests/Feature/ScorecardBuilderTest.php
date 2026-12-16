<?php

use App\Models\ScorecardTemplate;
use App\Models\User;
use Livewire\Livewire;

test('drag ordering moves a category across the list with its sample values and active editor', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')
        ->set('name', 'Scoring areas')->set('gameName', 'Example game')
        ->set('rows.0.label', 'Science')->set('rows.0.type', 'sets')->set('rows.0.inputsText', "A\nB\nC")->set('rows.0.factor', '7')
        ->call('addCategory')->set('rows.1.label', 'Coins')->set('rows.1.type', 'count')->set('rows.1.divisor', 3)
        ->call('addCategory')->set('rows.2.label', 'Points')->set('previewValues', ['3', '2', '1', '8', '10']);
    $key = $page->get('rowKeys')[0];
    $page->call('selectCategory', $key);

    $page->call('reorderCategory', $key, 2);

    $page->assertSet('rows.0.label', 'Coins')->assertSet('rows.1.label', 'Points')->assertSet('rows.2.label', 'Science')
        ->assertSet('previewValues', ['8', '10', '3', '2', '1'])->assertSet('activeRowKey', $key);
    expect($page->get('livePreview')['total'])->toBe('19.00');
    $page->call('save')->assertHasNoErrors();
    expect(ScorecardTemplate::query()->sole()->definition['categories'])->toBe(['Coins', 'Points', 'Science']);
});

test('drag ordering ignores stale keys and positions outside the design', function (string $key, int $position) {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')->set('rows.0.label', 'First')
        ->call('addCategory')->set('rows.1.label', 'Second')->set('previewValues', ['1', '2']);
    $dragKey = $key === 'known' ? $page->get('rowKeys')[0] : $key;

    $page->call('reorderCategory', $dragKey, $position);

    $page->assertSet('rows.0.label', 'First')->assertSet('rows.1.label', 'Second')->assertSet('previewValues', ['1', '2']);
})->with(['stale key' => ['missing', 1], 'negative position' => ['known', -1], 'outside list' => ['known', 2]]);

test('threshold controls edit add and remove pairs and save the existing reusable JSON format', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')
        ->set('name', 'Fields scoring')->set('gameName', 'Farm')->set('rows.0.label', 'Fields')->set('rows.0.type', 'threshold')
        ->set('rows.0.thresholdText', "0: -1\n2: 1");
    $key = $page->get('rowKeys')[0];

    $page->call('addThreshold', $key)->set('thresholdValues.'.$key.'.2.minimum', '5')
        ->set('thresholdValues.'.$key.'.2.points', '4')->call('removeThreshold', $key, 1)->set('previewValues', ['6']);

    $page->assertSet('rows.0.thresholdText', "0: -1\n5: 4");
    expect($page->get('livePreview')['total'])->toBe('4.00');
    $page->call('save')->assertHasNoErrors();
    expect(ScorecardTemplate::query()->sole()->definition['rules'][0]['thresholds'])->toBe([
        ['minimum' => 0, 'points' => '-1'], ['minimum' => 5, 'points' => '4'],
    ]);
});

test('threshold controls preserve the zero row and reject invalid count order on saving', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')
        ->set('name', 'Fields scoring')->set('gameName', 'Farm')->set('rows.0.label', 'Fields')->set('rows.0.type', 'threshold')
        ->set('rows.0.thresholdText', "0: -1\n2: 1");
    $key = $page->get('rowKeys')[0];

    $page->call('removeThreshold', $key, 0)->set('thresholdValues.'.$key.'.1.minimum', '0')->call('save');

    $page->assertSet('rows.0.thresholdText', "0: -1\n0: 1")->assertHasErrors('rules.0');
    $this->assertDatabaseCount('scorecard_templates', 0);
});

test('saving opens the invalid category instead of leaving its errors in a collapsed editor', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')
        ->set('name', 'Farm scoring')->set('gameName', 'Farm')->set('rows.0.label', 'Fields')->set('rows.0.type', 'threshold')
        ->set('rows.0.thresholdText', 'invalid')->call('addCategory')->set('rows.1.label', 'Family');
    $invalidKey = $page->get('rowKeys')[0];

    $page->call('save');

    $page->assertHasErrors('rows.0.thresholdText')->assertSet('activeRowKey', $invalidKey)
        ->assertSee('Your design needs a few changes before saving');
    $this->assertDatabaseCount('scorecard_templates', 0);
});

test('removing the active category selects its neighbor and keeps stable keys for the remaining rules', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')->set('rows.0.label', 'First')
        ->call('addCategory')->set('rows.1.label', 'Second')->call('addCategory')->set('rows.2.label', 'Third');
    $keys = $page->get('rowKeys');

    $page->call('selectCategory', $keys[1])->call('removeCategory', 1);

    $page->assertSet('rowKeys', [$keys[0], $keys[2]])->assertSet('activeRowKey', $keys[2])->assertSet('rows.1.label', 'Third');
});

test('a category can be collapsed and reopened without losing its rule settings', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')
        ->set('rows.0.label', 'Coins')->set('rows.0.type', 'count')->set('rows.0.divisor', 3);
    $key = $page->get('rowKeys')[0];

    $page->call('selectCategory', $key)->assertSet('activeRowKey', null)->call('selectCategory', $key);

    $page->assertSet('activeRowKey', $key)->assertSet('rows.0.divisor', 3)->assertSet('rows.0.type', 'count');
});

test('threshold input edits made after dragging update the matching category and save immediately', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::scorecard-designs.edit')
        ->set('name', 'Farm scoring')->set('gameName', 'Farm')->set('rows.0.label', 'Fields')->set('rows.0.type', 'threshold')
        ->set('rows.0.thresholdText', "0: -1\n2: 1")->call('addCategory')->set('rows.1.label', 'Family');
    $key = $page->get('rowKeys')[0];
    $page->call('reorderCategory', $key, 1);

    $page->set('thresholdValues.'.$key.'.1.points', '7')->call('save');

    $page->assertHasNoErrors();
    $design = ScorecardTemplate::query()->sole();
    expect($design->definition['categories'])->toBe(['Family', 'Fields']);
    expect($design->definition['rules'][1]['thresholds'][1])->toBe(['minimum' => 2, 'points' => '7']);
});
