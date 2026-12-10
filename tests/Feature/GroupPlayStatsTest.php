<?php

use App\Actions\GroupPlayStats;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\GamePlay;
use App\Models\GamePlayParticipant;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\PlayOutcome;
use App\Models\User;
use Livewire\Livewire;

function statsFilters(array $overrides = []): array
{
    return array_replace(['game' => '', 'player' => '', 'from' => '', 'to' => ''], $overrides);
}

function statsPlay(GameNight $night, array $players, array $attributes = []): GamePlay
{
    $play = GamePlay::factory()->for($night)->create($attributes);
    foreach ($players as [$user, $won]) {
        $play->participants()->create(['user_id' => $user->id, 'score' => 10, 'is_winner' => $won]);
    }

    return $play;
}

test('group stats require verification and current group access', function () {
    $group = Group::factory()->create();
    $this->get(route('groups.stats', $group))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('groups.stats', $group))->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->create())->get(route('groups.stats', $group))->assertNotFound();
    $membership = GroupMembership::factory()->for($group)->create();
    $this->actingAs($membership->user)->get(route('groups.stats', $group))->assertNotFound();
    $membership->update(['accepted_at' => now()]);
    $this->get(route('groups.stats', $group))->assertOk()->assertSee('Group stats & friendly competition');
});

test('sole wins ties and cooperative outcomes count separately without multiplying games', function () {
    $night = GameNight::factory()->create();
    $guest = User::factory()->create();
    statsPlay($night, [[$night->host, true], [$guest, false]]);
    statsPlay($night, [[$night->host, true], [$guest, true]]);
    statsPlay($night, [[$night->host, true], [$guest, true]], ['outcome' => PlayOutcome::CooperativeWin]);
    statsPlay($night, [[$night->host, false], [$guest, false]], ['outcome' => PlayOutcome::CooperativeLoss]);

    $report = app(GroupPlayStats::class)->summarize($night->group, $night->host, statsFilters());

    expect($report['totals'])->toMatchArray(['plays' => 4, 'competitive' => 2, 'wins' => 1, 'ties' => 1, 'coopWins' => 1, 'coopLosses' => 1]);
    expect($report['players'][$night->host_id])->toMatchArray(['plays' => 4, 'wins' => 1, 'ties' => 1, 'coopWins' => 1, 'coopLosses' => 1]);
    expect($report['players'][$guest->id])->toMatchArray(['plays' => 4, 'wins' => 0, 'ties' => 1]);
    expect($report['games']['manual:cascadia']['plays'])->toBe(4);
});

test('filters combine and remain scoped to the selected group', function () {
    $night = GameNight::factory()->create();
    $other = GameNight::factory()->create();
    $guest = User::factory()->create();
    statsPlay($night, [[$guest, true]], ['played_at' => '2026-12-01 00:00:00', 'game_name' => 'Azul']);
    statsPlay($night, [[$guest, true]], ['played_at' => '2026-12-02 23:59:59', 'game_name' => 'Azul']);
    statsPlay($night, [[$guest, true]], ['played_at' => '2026-12-03 00:00:00', 'game_name' => 'Azul']);
    statsPlay($night, [[$night->host, true]], ['played_at' => '2026-12-02 12:00:00', 'game_name' => 'Other game']);
    statsPlay($other, [[$guest, true]], ['played_at' => '2026-12-01 12:00:00', 'game_name' => 'Azul']);

    $report = app(GroupPlayStats::class)->summarize($night->group, $night->host, statsFilters(['game' => 'Azul', 'player' => (string) $guest->id, 'from' => '2026-12-01', 'to' => '2026-12-02']));

    expect($report['totals']['plays'])->toBe(2);
    expect(array_keys($report['players']))->toBe([$guest->id]);
});

test('player filtering retains the other winners when identifying ties', function () {
    $night = GameNight::factory()->create();
    $guest = User::factory()->create();
    statsPlay($night, [[$night->host, true], [$guest, true]]);

    $report = app(GroupPlayStats::class)->summarize($night->group, $night->host, statsFilters(['player' => (string) $guest->id]));

    expect($report['players'][$guest->id])->toMatchArray(['wins' => 0, 'ties' => 1]);
});

test('deleted winning players still distinguish ties while being omitted from standings', function () {
    $night = GameNight::factory()->create();
    $guest = User::factory()->create();
    statsPlay($night, [[$night->host, true], [$guest, true]]);
    $guest->delete();

    $report = app(GroupPlayStats::class)->summarize($night->group, $night->host, statsFilters());

    expect($report['players'])->toHaveCount(1);
    expect($report['players'][$night->host_id]['ties'])->toBe(1);
    expect($report['totals']['plays'])->toBe(1);
});

test('BGG snapshots group by id while manual names stay separate', function () {
    $night = GameNight::factory()->create();
    $game = Game::factory()->create();
    statsPlay($night, [[$night->host, true]], ['game_id' => $game->id, 'game_name' => 'Old title']);
    statsPlay($night, [[$night->host, true]], ['game_id' => $game->id, 'game_name' => 'New title']);
    statsPlay($night, [[$night->host, true]], ['game_name' => 'Old title']);

    $report = app(GroupPlayStats::class)->summarize($night->group, $night->host, statsFilters());

    expect($report['games'])->toHaveCount(2);
    expect($report['games']['bgg:'.$game->id]['plays'])->toBe(2);
});

test('invalid filters leave the last applied report intact', function (string $field, string $value) {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::groups.stats', ['group' => $group])
        ->set($field, $value)->call('apply')->assertHasErrors($field)->assertSet('filters', statsFilters());
})->with([['from', 'bad'], ['to', '2026-02-30'], ['player', '-1'], ['player', 'abc'], ['game', str_repeat('a', 256)]]);

test('inverted date ranges are rejected and clear resets filters', function () {
    $group = Group::factory()->create();
    Livewire::actingAs($group->owner)->test('pages::groups.stats', ['group' => $group])->set('from', '2026-12-02')->set('to', '2026-12-01')->call('apply')->assertHasErrors('to')
        ->call('clear')->assertHasNoErrors()->assertSet('filters', statsFilters());
});

test('stale stats pages cannot be accessed after leaving the group', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $page = Livewire::actingAs($membership->user)->test('pages::groups.stats', ['group' => $membership->group]);
    $membership->delete();

    $page->call('apply')->assertNotFound();
});

test('reports show escaped names and links without exposing another groups options', function () {
    $night = GameNight::factory()->create();
    $guest = User::factory()->create(['name' => '<script>player()</script>']);
    $play = statsPlay($night, [[$guest, true]], ['game_name' => '<script>game()</script>']);
    $other = GameNight::factory()->create();
    statsPlay($other, [[$other->host, true]], ['game_name' => 'Secret other game']);

    $this->actingAs($night->host)->get(route('groups.stats', $night->group))->assertOk()->assertSee($guest->name)->assertSee($play->game_name)
        ->assertDontSee($guest->name, false)->assertDontSee($play->game_name, false)->assertDontSee('Secret other game')->assertSee(route('game-nights.show', $night));
});

test('summaries include every play across query batches and reflect corrections', function () {
    $night = GameNight::factory()->create();
    GamePlay::factory()->count(101)->for($night)->has(GamePlayParticipant::factory()->state(['user_id' => $night->host_id]), 'participants')->create();
    $stats = app(GroupPlayStats::class);
    expect($stats->summarize($night->group, $night->host, statsFilters())['totals']['plays'])->toBe(101);
    GamePlay::query()->firstOrFail()->update(['outcome' => PlayOutcome::CooperativeLoss]);

    $report = $stats->summarize($night->group, $night->host, statsFilters());

    expect($report['totals'])->toMatchArray(['plays' => 101, 'competitive' => 100, 'coopLosses' => 1]);
});

test('applying filters updates both the report and result list', function () {
    $night = GameNight::factory()->create();
    statsPlay($night, [[$night->host, true]], ['game_name' => 'Azul']);
    statsPlay($night, [[$night->host, true]], ['game_name' => 'Cascadia']);

    Livewire::actingAs($night->host)->test('pages::groups.stats', ['group' => $night->group])->set('game', 'Azul')->call('apply')
        ->assertHasNoErrors()->assertSet('filters.game', 'Azul')->assertSet('report.totals.plays', 1)
        ->call('clear')->assertSet('report.totals.plays', 2);
});
