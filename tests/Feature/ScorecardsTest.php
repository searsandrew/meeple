<?php

use App\Actions\ManageScorecards;
use App\Actions\ScorecardLayouts;
use App\Models\GameNight;
use App\Models\GamePlay;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\Scorecard;
use App\Models\ScorecardTemplate;
use App\Models\User;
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

function scorecardNight(array $attributes = []): GameNight
{
    return GameNight::factory()->create(array_replace(['starts_at' => '2026-12-09 18:00:00', 'ends_at' => '2026-12-09 22:00:00'], $attributes));
}

function scorecardGuest(GameNight $night, RsvpStatus $status = RsvpStatus::Going): User
{
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $night->invitations()->create(['user_id' => $member->user_id, 'status' => $status]);

    return $member->user;
}

function legacyScorecardExamples(): array
{
    $base = ['name' => 'Example edition', 'gameName' => 'Wingspan', 'direction' => 'highest', 'tieLabel' => 'Unused food tokens', 'tieDirection' => 'highest'];

    return [
        'wingspan' => array_replace($base, ['categories' => ['Birds', 'Bonus cards', 'End-of-round goals', 'Eggs', 'Food cached on birds', 'Tucked cards']]),
        'seven-wonders' => array_replace($base, ['gameName' => '7 Wonders', 'categories' => ['Wonder stages', 'Treasury points', 'Military conflicts', 'Blue cards', 'Yellow cards', 'Science points', 'Purple cards'], 'tieLabel' => 'Coins remaining']),
        'agricola-revised' => array_replace($base, ['gameName' => 'Agricola', 'categories' => ['Fields', 'Bonus points (including card penalties and begging)'], 'tieLabel' => 'Building resources remaining']),
        'agricola-original' => array_replace($base, ['gameName' => 'Agricola', 'categories' => ['Fields', 'Bonus points', 'Begging penalties'], 'tieLabel' => '']),
    ];
}

function startScorecard(GameNight $night, array $players = [], string $layout = 'wingspan'): Scorecard
{
    if (isset(legacyScorecardExamples()[$layout])) {
        $template = app(ManageScorecards::class)->saveTemplate($night, $night->host, legacyScorecardExamples()[$layout]);
        $layout = 'saved:'.$template->id;
    }

    return app(ManageScorecards::class)->create($night, $night->host, $layout, $players ?: [$night->host_id], '2026-12-09T13:00');
}

function enterCardScores(Scorecard $card, User $actor, int $userId, array $scores, int|string|null $tie = 0): void
{
    $entry = $card->entries()->where('user_id', $userId)->firstOrFail();
    app(ManageScorecards::class)->submit($card, $actor, $entry->id, $scores, $tie, $entry->revision);
}

function finalizeCard(Scorecard $card, User $host): GamePlay
{
    return app(ManageScorecards::class)->finalize($card->fresh(), $host, $card->fresh()->revision);
}

test('legacy JSON layouts still calculate signed category scores without game specific code', function () {
    $layouts = app(ScorecardLayouts::class);
    foreach (legacyScorecardExamples() as $definition) {
        $definition = $layouts->validate($definition);
        $values = array_fill(0, count($definition['categories']), '0');
        $values[0] = '-2.75';

        expect($layouts->score($definition, $values)[0])->toBe('-2.75');
    }
});

test('host can start a scorecard through the event screen without recording a play', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);

    $template = app(ManageScorecards::class)->saveTemplate($night, $night->host, legacyScorecardExamples()['wingspan']);
    Livewire::actingAs($night->host)->test('game-night-scorecards', ['gameNight' => $night])->set('layout', 'saved:'.$template->id)->set('userIds', [$night->host_id, $guest->id])
        ->set('playedAt', '2026-12-09T13:00')->call('start')->assertHasNoErrors()->assertRedirect(route('scorecards.show', Scorecard::query()->sole()));

    $this->assertDatabaseCount('scorecard_entries', 2);
    $this->assertDatabaseCount('game_plays', 0);
    $this->assertDatabaseHas('scorecards', ['game_name' => 'Wingspan', 'played_at' => '2026-12-09 19:00:00', 'finalized_at' => null]);
});

test('players enter their own scores while the host can enter every score', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id]);
    $guestEntry = $card->entries()->where('user_id', $guest->id)->firstOrFail();

    Livewire::actingAs($guest)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $guestEntry->id)
        ->set('scores', ['40', '8', '9', '6', '2', '3'])->set('tieValue', '4')->call('saveEntry')->assertHasNoErrors()->assertSee('Total: 68.00');
    enterCardScores($card, $night->host, $night->host_id, ['30', '0', '0', '0', '0', '0']);

    expect($guestEntry->fresh()->scores)->toBe(['40.00', '8.00', '9.00', '6.00', '2.00', '3.00']);
    $this->assertDatabaseCount('game_plays', 0);
});

test('other players cannot edit a different scorecard entry', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id]);
    $hostEntry = $card->entries()->where('user_id', $night->host_id)->firstOrFail();

    Livewire::actingAs($guest)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $hostEntry->id)->assertForbidden();
    expect(fn () => app(ManageScorecards::class)->submit($card, $guest, $hostEntry->id, ['1', '1', '1', '1', '1', '1'], 0, 1))->toThrow(HttpException::class);

    expect($hostEntry->fresh()->scores)->toBeNull();
});

test('unselected group members may read but cannot submit or finalize', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night);

    expect(Gate::forUser($guest)->allows('view', $card))->toBeTrue();
    expect(Gate::forUser($guest)->allows('enterScores', $card))->toBeFalse();
    expect(Gate::forUser($guest)->allows('manage', $card))->toBeFalse();
    Livewire::actingAs($guest)->test('pages::scorecards.show', ['scorecard' => $card])->call('finalize')->assertForbidden();
});

test('scorecards require verified sign in and group access', function () {
    $card = Scorecard::factory()->create();
    $this->get(route('scorecards.show', $card))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('scorecards.show', $card))->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->create())->get(route('scorecards.show', $card))->assertNotFound();
});

test('only the host can create layouts or cards and only after the event starts', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    Livewire::actingAs($guest)->test('game-night-scorecards', ['gameNight' => $night])->call('start')->assertForbidden();
    Livewire::test('game-night-scorecards', ['gameNight' => $night])->call('customize')->assertForbidden();
    $night->update(['starts_at' => now()->addDay()]);
    Livewire::actingAs($night->host)->test('game-night-scorecards', ['gameNight' => $night])->call('start')->assertForbidden();
});

test('unconfirmed guests cannot be added to a scorecard', function (RsvpStatus $status) {
    $night = scorecardNight();
    $guest = scorecardGuest($night, $status);

    expect(fn () => startScorecard($night, [$guest->id]))->toThrow(ValidationException::class, 'Choose only the host and confirmed attendees');

    $this->assertDatabaseCount('scorecards', 0);
})->with([RsvpStatus::Invited, RsvpStatus::Waitlisted, RsvpStatus::Offered, RsvpStatus::Declined, RsvpStatus::Expired, RsvpStatus::Revoked]);

test('all point categories and a required tie breaker must be explicitly filled', function (array $scores, int|string|null $tie) {
    $night = scorecardNight();
    $card = startScorecard($night);

    expect(fn () => enterCardScores($card, $night->host, $night->host_id, $scores, $tie))->toThrow(ValidationException::class);

    expect($card->entries()->sole()->scores)->toBeNull();
})->with([
    'missing category' => [['1', '1'], 0], 'blank category' => [['1', '', '0', '0', '0', '0'], 0],
    'non numeric' => [['abc', '0', '0', '0', '0', '0'], 0], 'too precise' => [['1.001', '0', '0', '0', '0', '0'], 0],
    'scientific notation' => [['1e3', '0', '0', '0', '0', '0'], 0], 'too large' => [['1000001', '0', '0', '0', '0', '0'], 0],
    'missing tie breaker' => [['0', '0', '0', '0', '0', '0'], ''], 'negative tie breaker' => [['0', '0', '0', '0', '0', '0'], -1],
]);

test('incomplete scorecards cannot be finalized', function () {
    $night = scorecardNight();
    $card = startScorecard($night);

    Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('finalize')->assertHasErrors('scorecard')->assertSee('Every player must save');

    $this->assertDatabaseCount('game_plays', 0);
});

test('negative category points and decimal totals use exact arithmetic', function () {
    $night = scorecardNight();
    $card = startScorecard($night, layout: 'seven-wonders');
    enterCardScores($card, $night->host, $night->host_id, ['0.10', '0.20', '-3', '0', '0', '7', '0'], 4);

    $play = finalizeCard($card, $night->host);

    expect($play->participants->sole()->score)->toBe('4.30');
});

test('tie breakers choose among tied totals without increasing scores', function (string $preset) {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id], $preset);
    $scores = array_fill(0, count($card->definition['categories']), '0');
    $scores[0] = '50';
    enterCardScores($card, $night->host, $night->host_id, $scores, 3);
    enterCardScores($card, $guest, $guest->id, $scores, 5);

    $play = finalizeCard($card, $night->host);

    expect($play->participants->pluck('score')->all())->toBe(['50.00', '50.00']);
    expect($play->participants->where('is_winner', true)->pluck('user_id')->all())->toBe([$guest->id]);
})->with(['wingspan', 'seven-wonders', 'agricola-revised']);

test('equal totals and equal tie breakers share victory', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id]);
    foreach ([$night->host, $guest] as $user) {
        enterCardScores($card, $user, $user->id, ['10', '0', '0', '0', '0', '0'], 2);
    }

    $play = finalizeCard($card, $night->host);

    expect($play->participants->where('is_winner', true))->toHaveCount(2);
});

test('original Agricola shares tied totals without a resource tie breaker', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id], 'agricola-original');
    $scores = array_fill(0, count($card->definition['categories']), '1');
    foreach ([$night->host, $guest] as $user) {
        enterCardScores($card, $user, $user->id, $scores, null);
    }

    expect(finalizeCard($card, $night->host)->participants->where('is_winner', true))->toHaveCount(2);
});

test('only tied leaders use the tie breaker', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id]);
    enterCardScores($card, $night->host, $night->host_id, ['10', '0', '0', '0', '0', '0'], 0);
    enterCardScores($card, $guest, $guest->id, ['9', '0', '0', '0', '0', '0'], 99);

    expect(finalizeCard($card, $night->host)->participants->where('is_winner', true)->pluck('user_id')->all())->toBe([$night->host_id]);
});

test('finalization is idempotent and locks entries', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    enterCardScores($card, $night->host, $night->host_id, ['1', '2', '3', '4', '5', '6']);
    $play = finalizeCard($card, $night->host);

    expect(finalizeCard($card, $night->host)->id)->toBe($play->id);
    expect(Gate::forUser($night->host)->allows('enterScores', $card->fresh()))->toBeFalse();
    Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card->fresh()])->call('editEntry', $card->entries()->sole()->id)->assertForbidden();
    $this->assertDatabaseCount('game_plays', 1);
});

test('reopening and finalizing corrects the same play while preserving previous finalized results in between', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    enterCardScores($card, $night->host, $night->host_id, ['1', '0', '0', '0', '0', '0']);
    $play = finalizeCard($card, $night->host);
    app(ManageScorecards::class)->reopen($card->fresh(), $night->host, $card->fresh()->revision);
    enterCardScores($card, $night->host, $night->host_id, ['2', '0', '0', '0', '0', '0']);
    expect($play->fresh()->participants->sole()->score)->toBe('1.00');

    expect(finalizeCard($card, $night->host)->id)->toBe($play->id);

    expect($play->fresh()->participants->sole()->score)->toBe('2.00');
    expect($play->fresh()->revision)->toBe(2);
    $this->assertDatabaseCount('game_plays', 1);
});

test('stale entry editors cannot overwrite a newer score', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    $entry = $card->entries()->sole();
    $page = Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $entry->id)->set('scores', ['9', '0', '0', '0', '0', '0'])->set('tieValue', '0');
    enterCardScores($card, $night->host, $night->host_id, ['1', '0', '0', '0', '0', '0']);

    $page->call('saveEntry')->assertHasErrors('scores')->assertSee('This score changed');

    expect($entry->fresh()->scores[0])->toBe('1.00');
});

test('host must review new totals before finalizing a stale page', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    $page = Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card]);
    enterCardScores($card, $night->host, $night->host_id, ['1', '0', '0', '0', '0', '0']);

    $page->call('finalize')->assertHasErrors('scorecard')->assertSee('Scores changed since your last review');
    $page->call('refreshCard')->call('finalize')->assertHasNoErrors();

    $this->assertDatabaseCount('game_plays', 1);
});

test('entries cannot be submitted through a different scorecard', function () {
    $night = scorecardNight();
    $first = startScorecard($night);
    $other = startScorecard($night);

    expect(fn () => app(ManageScorecards::class)->submit($first, $night->host, $other->entries()->sole()->id, ['0', '0', '0', '0', '0', '0'], 0, 1))->toThrow(ModelNotFoundException::class);
});

test('removed group members cannot save stale entries', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$guest->id]);
    $page = Livewire::actingAs($guest)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $card->entries()->sole()->id);
    $night->group->memberships()->where('user_id', $guest->id)->delete();

    $page->call('saveEntry')->assertNotFound();
});

test('custom layouts support expansions lowest score wins and a lowest tie breaker', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $definition = ['name' => 'House variant', 'gameName' => 'Custom game', 'categories' => ['Points', 'Penalties', 'Expansion points'], 'direction' => 'lowest', 'tieLabel' => 'Mistakes', 'tieDirection' => 'lowest'];
    $template = app(ManageScorecards::class)->saveTemplate($night, $night->host, $definition);
    $card = startScorecard($night, [$night->host_id, $guest->id], 'saved:'.$template->id);
    $entry = $card->entries()->where('user_id', $night->host_id)->sole();
    enterCardScores($card, $night->host, $night->host_id, ['10', '-4', '0'], 1);
    enterCardScores($card, $guest, $guest->id, ['10', '-4', '0'], 3);
    $template->update(['definition' => legacyScorecardExamples()['wingspan']]);

    $play = finalizeCard($card, $night->host);

    expect($card->fresh()->definition)->toEqual($definition);
    expect($play->participants->where('is_winner', true)->pluck('user_id')->all())->toBe([$night->host_id]);
    expect($entry->fresh()->scores)->toBe(['10.00', '-4.00', '0.00']);
});

test('layouts from other groups cannot be used', function () {
    $night = scorecardNight();
    $template = ScorecardTemplate::factory()->create();

    expect(fn () => startScorecard($night, layout: 'saved:'.$template->id))->toThrow(ModelNotFoundException::class);
});

test('invalid reusable layouts cannot be saved', function (array $overrides, string $field) {
    $night = scorecardNight();
    $definition = array_replace(legacyScorecardExamples()['wingspan'], $overrides);

    try {
        app(ManageScorecards::class)->saveTemplate($night, $night->host, $definition);
        $this->fail('Invalid layout was saved.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }
    $this->assertDatabaseCount('scorecard_templates', 0);
})->with([
    'empty title' => [['name' => ' '], 'name'], 'missing game' => [['gameName' => ''], 'gameName'],
    'no categories' => [['categories' => []], 'categories'], 'too many categories' => [['categories' => array_fill(0, 31, 'Points')], 'categories'],
    'duplicate categories' => [['categories' => ['Points', 'points']], 'categories.0'], 'blank category' => [['categories' => ['']], 'categories.0'],
    'invalid winner rule' => [['direction' => 'manual'], 'direction'], 'invalid tie rule' => [['tieDirection' => 'manual'], 'tieDirection'],
]);

test('custom layouts can be created from the Flux form', function () {
    $night = scorecardNight();

    Livewire::actingAs($night->host)->test('pages::scorecard-designs.edit')->set('name', 'Wingspan with Oceania')->set('gameName', 'Wingspan')
        ->set('rows.0.label', 'Nectar points')->call('save')->assertHasNoErrors()->assertRedirect(route('scorecard-designs.show', ScorecardTemplate::query()->sole()));

    expect(ScorecardTemplate::query()->sole()->definition['categories'])->toContain('Nectar points');
});

test('scorecard finalized results cannot be overwritten by the ordinary play editor', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    enterCardScores($card, $night->host, $night->host_id, ['1', '0', '0', '0', '0', '0']);
    $play = finalizeCard($card, $night->host);

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->assertSee('View scorecard')->call('edit', $play->id)->call('save')->assertHasErrors('play')->assertSee('Reopen the linked scorecard');

    expect($play->fresh()->participants->sole()->score)->toBe('1.00');
});

test('scorecard titles categories and player names are escaped', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $guest->update(['name' => '<script>player()</script>']);
    $template = app(ManageScorecards::class)->saveTemplate($night, $night->host, ['name' => '<script>layout()</script>', 'gameName' => '<script>game()</script>', 'categories' => ['<script>category()</script>'], 'direction' => 'highest', 'tieLabel' => '', 'tieDirection' => 'highest']);
    $card = startScorecard($night, [$guest->id], 'saved:'.$template->id);

    $this->actingAs($guest)->get(route('scorecards.show', $card))->assertOk()->assertSee($guest->name)->assertDontSee($guest->name, false)
        ->assertSee($card->game_name)->assertDontSee($card->game_name, false)->assertDontSee('<script>category()</script>', false)->assertDontSee('<script>layout()</script>', false);
});

test('independent players can save entries from the same initial card revision', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id]);
    $entries = $card->entries()->get()->keyBy('user_id');

    app(ManageScorecards::class)->submit($card, $night->host, $entries[$night->host_id]->id, ['1', '0', '0', '0', '0', '0'], 0, 1);
    app(ManageScorecards::class)->submit($card, $guest, $entries[$guest->id]->id, ['2', '0', '0', '0', '0', '0'], 0, 1);

    expect($card->fresh()->revision)->toBe(3);
    expect(finalizeCard($card, $night->host)->participants->where('is_winner', true)->pluck('user_id')->all())->toBe([$guest->id]);
});

test('draft entries survive account deletion and can be corrected anonymously', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$guest->id]);
    $entry = $card->entries()->sole();
    $guest->delete();

    Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->assertSee('Deleted player')->call('editEntry', $entry->id)
        ->set('scores', ['1', '0', '0', '0', '0', '0'])->set('tieValue', 0)->call('saveEntry')->assertHasNoErrors()->call('finalize')->assertHasNoErrors();

    expect($card->fresh()->gamePlay->participants->sole()->user_id)->toBeNull();
});

test('lowest score wins when totals differ', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $template = app(ManageScorecards::class)->saveTemplate($night, $night->host, ['name' => 'Low wins', 'gameName' => 'Low wins', 'categories' => ['Points'], 'direction' => 'lowest', 'tieLabel' => '', 'tieDirection' => 'highest']);
    $card = startScorecard($night, [$night->host_id, $guest->id], 'saved:'.$template->id);
    enterCardScores($card, $night->host, $night->host_id, ['-4'], null);
    enterCardScores($card, $guest, $guest->id, ['-3'], null);

    expect(finalizeCard($card, $night->host)->participants->where('is_winner', true)->pluck('user_id')->all())->toBe([$night->host_id]);
});

test('invalid dates rosters and layouts do not create scorecards', function (array $overrides) {
    $night = scorecardNight();
    $template = app(ManageScorecards::class)->saveTemplate($night, $night->host, legacyScorecardExamples()['wingspan']);
    $input = array_replace(['layout' => 'saved:'.$template->id, 'userIds' => [$night->host_id], 'playedAt' => '2026-12-09T13:00'], $overrides);

    expect(fn () => app(ManageScorecards::class)->create($night, $night->host, $input['layout'], $input['userIds'], $input['playedAt']))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('scorecards', 0);
})->with([
    [['playedAt' => 'bad']], [['playedAt' => '2026-12-09T11:00']], [['playedAt' => '2026-12-11T13:00']],
    [['userIds' => []]], [['userIds' => [999999]]], [['layout' => 'unknown']], [['layout' => 'custom']],
]);

test('canceled dates keep scorecards readable and reject submissions', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    $night->update(['canceled_at' => now()]);

    $this->actingAs($night->host)->get(route('scorecards.show', $card))->assertOk();
    Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $card->entries()->sole()->id)->assertForbidden();
    Livewire::test('pages::scorecards.show', ['scorecard' => $card])->call('finalize')->assertForbidden();
});

test('reopening invalidates entry forms from before finalization', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    enterCardScores($card, $night->host, $night->host_id, ['1', '0', '0', '0', '0', '0']);
    $entry = $card->entries()->sole();
    finalizeCard($card, $night->host);
    app(ManageScorecards::class)->reopen($card->fresh(), $night->host, $card->fresh()->revision);

    expect(fn () => app(ManageScorecards::class)->submit($card, $night->host, $entry->id, ['9', '0', '0', '0', '0', '0'], 0, $entry->revision))->toThrow(ValidationException::class, 'This score changed');
});

test('draft previews calculate every reusable rule without saving scores', function () {
    $night = scorecardNight();
    $direct = app(ScorecardLayouts::class)->direct('Points');
    $definition = [
        'name' => 'Mixed rules', 'gameName' => 'Example game', 'categories' => ['Printed points', 'Coins', 'Symbols', 'Fields'],
        'direction' => 'highest', 'tieLabel' => '', 'tieDirection' => 'highest', 'version' => 2,
        'rules' => [
            $direct,
            array_replace($direct, ['type' => 'count', 'inputs' => ['Coins'], 'divisor' => 3]),
            array_replace($direct, ['type' => 'sets', 'inputs' => ['A', 'B', 'C'], 'factor' => '7', 'squares' => true]),
            array_replace($direct, ['type' => 'threshold', 'inputs' => ['Fields'], 'thresholds' => [['minimum' => 0, 'points' => '-1'], ['minimum' => 5, 'points' => '3']]]),
        ],
    ];
    $template = app(ManageScorecards::class)->saveTemplate($night, $night->host, $definition);
    $card = startScorecard($night, layout: 'saved:'.$template->id);
    $entry = $card->entries()->sole();

    $page = Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])
        ->call('editEntry', $entry->id)->set('scores', ['-2.50', '7', '2', '1', '1', '5']);

    expect($page->instance()->preview)->toBe(['scores' => ['-2.50', '2.00', '13.00', '3.00'], 'total' => '15.50']);
    expect($entry->fresh()->scores)->toBeNull();
    expect($card->fresh()->revision)->toBe(1);
});

test('invalid preview values do not save and validation keeps the draft available', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    $entry = $card->entries()->sole();
    $page = Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $entry->id);

    $page->set('scores', ['bad', '', '', '', '', ''])->set('tieValue', '0');
    expect($page->instance()->preview)->toBeNull();
    $page->call('saveEntry')->assertHasErrors('scores.0')->assertSet('editingEntryId', $entry->id)->assertSet('scores.0', 'bad');
    expect($entry->fresh()->scores)->toBeNull();
});

test('polling preserves a draft and identifies conflicting saved scores', function () {
    $night = scorecardNight();
    $card = startScorecard($night);
    $entry = $card->entries()->sole();
    $page = Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $entry->id)
        ->set('scores', ['9', '0', '0', '0', '0', '0'])->set('tieValue', '0');
    enterCardScores($card, $night->host, $night->host_id, ['1', '0', '0', '0', '0', '0']);

    $page->call('refreshCard')->assertSet('scores.0', '9')->assertSee('Saved scores changed')->assertSee('Reload saved entry');

    expect($page->instance()->preview['total'])->toBe('9.00');
    expect($entry->fresh()->scores[0])->toBe('1.00');
});

test('switching players or finalizing cannot discard an open draft', function () {
    $night = scorecardNight();
    $guest = scorecardGuest($night);
    $card = startScorecard($night, [$night->host_id, $guest->id]);
    $own = $card->entries()->where('user_id', $night->host_id)->sole();
    $other = $card->entries()->where('user_id', $guest->id)->sole();
    $page = Livewire::actingAs($night->host)->test('pages::scorecards.show', ['scorecard' => $card])->call('editEntry', $own->id)->set('scores.0', '9');

    $page->call('editEntry', $other->id)->assertHasErrors('scores')->assertSet('editingEntryId', $own->id)->assertSet('scores.0', '9');
    $page->call('finalize')->assertHasErrors('scorecard')->assertSet('editingEntryId', $own->id);

    $this->assertDatabaseCount('game_plays', 0);
    expect($own->fresh()->scores)->toBeNull();
});
