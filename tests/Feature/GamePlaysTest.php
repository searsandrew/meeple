<?php

use App\Actions\ManageGamePlays;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\GamePlay;
use App\Models\GroupMembership;
use App\Models\PlayOutcome;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 20:00:00');
    Cache::flush();
});

function playedNight(array $attributes = []): GameNight
{
    return GameNight::factory()->create(array_replace([
        'starts_at' => '2026-12-09 18:00:00', 'ends_at' => '2026-12-09 22:00:00', 'scheduled_date' => '2026-12-09',
    ], $attributes));
}

function playGuest(GameNight $night, RsvpStatus $status = RsvpStatus::Going): User
{
    $membership = GroupMembership::factory()->for($night->group)->accepted()->create();
    $night->invitations()->create(['user_id' => $membership->user_id, 'status' => $status]);

    return $membership->user;
}

function playPlayer(User $user, string $score = '42', bool $winner = true): array
{
    return ['id' => null, 'userId' => $user->id, 'selected' => true, 'score' => $score, 'winner' => $winner];
}

function playInput(GameNight $night, array $overrides = []): array
{
    return array_replace(['gameId' => '', 'gameName' => 'Cascadia', 'playedAt' => '2026-12-09T13:00',
        'outcome' => 'competitive', 'notes' => '', 'players' => [playPlayer($night->host)]], $overrides);
}

function savePlay(GameNight $night, array $overrides = []): GamePlay
{
    app(ManageGamePlays::class)->save($night, $night->host, playInput($night, $overrides));

    return $night->plays()->latest('id')->firstOrFail();
}

test('hosts can log manual games with scores through the event screen', function () {
    $night = playedNight();

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('newPlay')
        ->set('gameName', 'Homemade game')->set('playedAt', '2026-12-09T13:00')->set('players.0.score', '-3.25')->set('players.0.winner', true)
        ->call('save')->assertHasNoErrors()->assertSee('Homemade game')->assertSee('Score: -3.25')->assertSee('Winner')->assertSet('showForm', false);

    $this->assertDatabaseHas('game_plays', ['game_night_id' => $night->id, 'game_name' => 'Homemade game', 'played_at' => '2026-12-09 19:00:00', 'outcome' => 'competitive', 'revision' => 1]);
    $this->assertDatabaseHas('game_play_participants', ['user_id' => $night->host_id, 'score' => -3.25, 'is_winner' => true]);
});

test('BGG games use canonical titles and do not depend on the API', function () {
    $night = playedNight();
    $game = Game::factory()->create(['name' => 'Cascadia']);
    $night->selectedGames()->attach($game);
    config(['services.bgg.token' => null]);

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('newPlay')->assertSee('Cascadia');
    $play = savePlay($night, ['gameId' => $game->id, 'gameName' => 'Forged title']);

    expect($play->game_id)->toBe($game->id);
    expect($play->game_name)->toBe('Cascadia');
});

test('competitive winners are explicit and ties allow multiple winners', function () {
    $night = playedNight();
    $guest = playGuest($night);

    $play = savePlay($night, ['players' => [playPlayer($night->host, '100', false), playPlayer($guest, '10', true)]]);
    expect($play->participants->where('is_winner', true)->pluck('user_id')->all())->toBe([$guest->id]);
    $tie = savePlay($night, ['players' => [playPlayer($night->host, '20'), playPlayer($guest, '20')]]);

    expect($tie->participants->where('is_winner', true))->toHaveCount(2);
    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()->assertSee('Tied winner');
});

test('cooperative results apply to every selected player', function (PlayOutcome $outcome, bool $won) {
    $night = playedNight();
    $guest = playGuest($night);

    $play = savePlay($night, ['outcome' => $outcome->value, 'players' => [playPlayer($night->host, '', ! $won), playPlayer($guest, '', ! $won)]]);

    expect($play->participants->pluck('is_winner')->all())->toBe([$won, $won]);
    expect($play->participants->pluck('score')->all())->toBe([null, null]);
    $this->actingAs($guest)->get(route('plays.index'))->assertOk()->assertSee($outcome->label());
})->with([[PlayOutcome::CooperativeWin, true], [PlayOutcome::CooperativeLoss, false]]);

test('hosts need not participate in every game', function () {
    $night = playedNight();
    $guest = playGuest($night);

    $play = savePlay($night, ['players' => [playPlayer($guest)]]);

    expect($play->participants->pluck('user_id')->all())->toBe([$guest->id]);
});

test('unconfirmed RSVP states cannot be added as new players', function (RsvpStatus $status) {
    $night = playedNight();
    $guest = playGuest($night, $status);

    expect(fn () => savePlay($night, ['players' => [playPlayer($guest)]]))->toThrow(ValidationException::class, 'Only the host and confirmed attendees');

    $this->assertDatabaseCount('game_plays', 0);
})->with([RsvpStatus::Invited, RsvpStatus::Declined, RsvpStatus::Waitlisted, RsvpStatus::Offered, RsvpStatus::Expired, RsvpStatus::Revoked]);

test('confirmed attendees who left the group cannot be added to new plays', function () {
    $night = playedNight();
    $guest = playGuest($night);
    $night->group->memberships()->where('user_id', $guest->id)->delete();

    expect(fn () => savePlay($night, ['players' => [playPlayer($guest)]]))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('game_plays', 0);
});

test('host can correct scores and outcomes after an attendee leaves', function () {
    $night = playedNight();
    $guest = playGuest($night);
    $play = savePlay($night, ['players' => [playPlayer($guest)]]);
    $night->group->memberships()->where('user_id', $guest->id)->delete();

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('edit', $play->id)
        ->set('players.0.score', '12.50')->set('outcome', 'cooperative-loss')->set('notes', 'Corrected result')->call('save')->assertHasNoErrors();

    expect($play->fresh()->revision)->toBe(2);
    expect($play->fresh()->outcome)->toBe(PlayOutcome::CooperativeLoss);
    $this->assertDatabaseHas('game_play_participants', ['game_play_id' => $play->id, 'user_id' => $guest->id, 'score' => 12.5, 'is_winner' => false]);
});

test('older editors cannot overwrite corrected results', function () {
    $night = playedNight();
    $play = savePlay($night);
    $first = Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('edit', $play->id);
    $second = Livewire::test('game-night-plays', ['gameNight' => $night])->call('edit', $play->id);
    $first->set('notes', 'Current correction')->call('save')->assertHasNoErrors();

    $second->set('notes', 'Stale correction')->call('save')->assertHasErrors('play')->assertSee('These results changed');

    expect($play->fresh()->notes)->toBe('Current correction');
});

test('play permissions allow only the host after the event starts', function () {
    $night = playedNight();
    $guest = playGuest($night);
    $other = User::factory()->create();

    expect(Gate::forUser($night->host)->allows('logPlays', $night))->toBeTrue();
    expect(Gate::forUser($guest)->allows('logPlays', $night))->toBeFalse();
    expect(Gate::forUser($other)->inspect('logPlays', $night)->status())->toBe(404);
    Livewire::actingAs($guest)->test('game-night-plays', ['gameNight' => $night])->call('newPlay')->assertForbidden();
    Livewire::actingAs($other)->test('game-night-plays', ['gameNight' => $night])->assertNotFound();
});

test('future and canceled dates cannot have plays logged', function (string $state) {
    $night = playedNight($state === 'future' ? ['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(4)] : ['canceled_at' => now()]);

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('newPlay')->assertForbidden();
    expect(fn () => savePlay($night))->toThrow(AuthorizationException::class);

    $this->assertDatabaseCount('game_plays', 0);
})->with(['future', 'canceled']);

test('results cannot be edited through another event', function () {
    $night = playedNight();
    $play = savePlay($night);
    $other = playedNight();

    Livewire::actingAs($other->host)->test('game-night-plays', ['gameNight' => $other])->call('edit', $play->id)->assertNotFound();
});

test('stale editors lose access when the host leaves the group', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $night = playedNight(['group_id' => $membership->group_id, 'host_id' => $membership->user_id]);
    $play = savePlay($night);
    $component = Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('edit', $play->id);
    $membership->delete();

    $component->call('save')->assertNotFound();

    expect($play->fresh()->revision)->toBe(1);
});

test('invalid play details cannot create results', function (array $overrides, string $field) {
    $night = playedNight();
    $input = playInput($night, $overrides);
    $component = Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('newPlay');
    foreach ($input as $property => $value) {
        $component->set($property, $value);
    }

    $component->call('save')->assertHasErrors($field);

    $this->assertDatabaseCount('game_plays', 0);
    $this->assertDatabaseCount('game_play_participants', 0);
})->with([
    'missing title' => [['gameName' => '  '], 'gameName'],
    'long title' => [['gameName' => str_repeat('a', 256)], 'gameName'],
    'missing catalog game' => [['gameId' => 99999], 'gameId'],
    'invalid date' => [['playedAt' => 'invalid'], 'playedAt'],
    'before event' => [['playedAt' => '2026-12-09T11:59'], 'playedAt'],
    'future result' => [['playedAt' => '2026-12-11T13:00'], 'playedAt'],
    'unknown outcome' => [['outcome' => 'something'], 'outcome'],
    'long notes' => [['notes' => str_repeat('a', 2001)], 'notes'],
    'no players' => [['players' => []], 'players'],
]);

test('invalid scores cannot create results', function (string $score) {
    $night = playedNight();

    expect(fn () => savePlay($night, ['players' => [playPlayer($night->host, $score)]]))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('game_plays', 0);
})->with(['abc', '1.234', '1e3', '10000000000', '-10000000000']);

test('competitive games require at least one selected winner', function () {
    $night = playedNight();

    expect(fn () => savePlay($night, ['players' => [playPlayer($night->host, '', false)]]))->toThrow(ValidationException::class, 'Select a winner');

    $this->assertDatabaseCount('game_plays', 0);
});

test('unselected players do not count as participants or winners', function () {
    $night = playedNight();
    $row = playPlayer($night->host);
    $row['selected'] = false;

    expect(fn () => savePlay($night, ['players' => [$row]]))->toThrow(ValidationException::class, 'Select at least one player');
});

test('a user cannot appear more than once in a play', function () {
    $night = playedNight();

    expect(fn () => savePlay($night, ['players' => [playPlayer($night->host), playPlayer($night->host)]]))->toThrow(ValidationException::class, 'Select each player only once');

    $this->assertDatabaseCount('game_plays', 0);
});

test('participant record ids cannot be borrowed from another play', function () {
    $night = playedNight();
    $first = savePlay($night);
    $second = savePlay($night);
    $row = playPlayer($night->host);
    $row['id'] = $first->participants->sole()->id;

    expect(fn () => app(ManageGamePlays::class)->save($night, $night->host, playInput($night, ['players' => [$row]]), $second->id, 1))
        ->toThrow(ValidationException::class, 'Choose players from this play');

    expect($second->fresh()->revision)->toBe(1);
});

test('play history requires verified sign in', function () {
    $this->get(route('plays.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('plays.index'))->assertRedirect(route('verification.notice'));
});

test('personal history only shows plays the signed in user took part in', function () {
    $night = playedNight();
    $guest = playGuest($night);
    savePlay($night, ['gameName' => 'Only host played']);
    savePlay($night, ['gameName' => 'Shared game', 'players' => [playPlayer($guest, '15')]]);

    $this->actingAs($guest)->get(route('plays.index', ['user' => $night->host_id]))->assertOk()->assertSee('Shared game')->assertSee('Your score: 15.00')->assertDontSee('Only host played');
});

test('former members keep personal results without event notes or other players details', function () {
    $night = playedNight();
    $guest = playGuest($night);
    savePlay($night, ['notes' => 'Private event play notes', 'players' => [playPlayer($night->host, '99'), playPlayer($guest, '10')]]);
    $night->group->memberships()->where('user_id', $guest->id)->delete();

    $this->actingAs($guest)->get(route('plays.index'))->assertOk()->assertSee('Cascadia')->assertSee('Your score: 10.00')
        ->assertDontSee('View game night')->assertDontSee('Private event play notes')->assertDontSee($night->host->name)->assertDontSee('99.00');
    $this->get(route('game-nights.show', $night))->assertNotFound();
});

test('deleted players results remain editable and anonymous', function () {
    $night = playedNight();
    $guest = playGuest($night);
    $play = savePlay($night, ['players' => [playPlayer($guest)]]);
    $guest->delete();

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->assertSee('Deleted player')->call('edit', $play->id)
        ->set('players.0.score', '12')->call('save')->assertHasNoErrors()->assertSee('Deleted player');

    $this->assertDatabaseHas('game_play_participants', ['game_play_id' => $play->id, 'user_id' => null, 'score' => 12]);
});

test('game title snapshots survive catalog deletion', function () {
    $night = playedNight();
    $game = Game::factory()->create(['name' => 'Recorded title']);
    $play = savePlay($night, ['gameId' => $game->id]);
    $game->delete();

    expect($play->fresh()->game_id)->toBeNull();
    expect($play->fresh()->game_name)->toBe('Recorded title');
    $this->actingAs($night->host)->get(route('plays.index'))->assertOk()->assertSee('Recorded title');
});

test('play titles notes and participant names are escaped', function () {
    $night = playedNight();
    $guest = playGuest($night);
    $guest->name = '<script>player()</script>';
    $guest->save();
    $play = savePlay($night, ['gameName' => '<script>game()</script>', 'notes' => '<script>notes()</script>', 'players' => [playPlayer($guest)]]);

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->assertSee($play->game_name)->assertSee($play->notes)->assertSee($guest->name)
        ->assertDontSee($play->game_name, false)->assertDontSee($play->notes, false)->assertDontSee($guest->name, false);
    $this->actingAs($guest)->get(route('plays.index'))->assertOk()->assertSee($play->game_name)->assertDontSee($play->game_name, false);
});

test('zero scores and unscored competitive wins are recorded correctly', function () {
    $night = playedNight();

    $zero = savePlay($night, ['players' => [playPlayer($night->host, '0')]]);
    $unscored = savePlay($night, ['players' => [playPlayer($night->host, '')]]);

    expect($zero->participants->sole()->score)->toBe('0.00');
    expect($unscored->participants->sole()->score)->toBeNull();
    expect($unscored->participants->sole()->is_winner)->toBeTrue();
});

test('hosts can change the players while correcting results', function () {
    $night = playedNight();
    $guest = playGuest($night);
    $play = savePlay($night);

    Livewire::actingAs($night->host)->test('game-night-plays', ['gameNight' => $night])->call('edit', $play->id)
        ->set('players.0.selected', false)->set('players.1.selected', true)->set('players.1.winner', true)->call('save')->assertHasNoErrors();

    expect($play->fresh()->participants->pluck('user_id')->all())->toBe([$guest->id]);
    $this->actingAs($night->host)->get(route('plays.index'))->assertOk()->assertSee('No plays recorded for you yet.');
});

test('non hosts cannot save results by bypassing the edit controls', function () {
    $night = playedNight();
    $guest = playGuest($night);

    expect(fn () => app(ManageGamePlays::class)->save($night, $guest, playInput($night)))->toThrow(AuthorizationException::class);

    $this->assertDatabaseCount('game_plays', 0);
});

test('pending group memberships do not qualify even with a confirmed RSVP', function () {
    $night = playedNight();
    $membership = GroupMembership::factory()->for($night->group)->create();
    $night->invitations()->create(['user_id' => $membership->user_id, 'status' => RsvpStatus::Going]);

    expect(fn () => savePlay($night, ['players' => [playPlayer($membership->user)]]))->toThrow(ValidationException::class);
});

test('nonexistent local times from a clock change are rejected', function () {
    $night = playedNight(['starts_at' => '2026-03-01 18:00:00', 'ends_at' => '2026-03-01 22:00:00']);

    expect(fn () => savePlay($night, ['playedAt' => '2026-03-08T02:30']))->toThrow(ValidationException::class, 'Choose a valid time');

    $this->assertDatabaseCount('game_plays', 0);
});

test('logging too many plays asks the host to wait', function () {
    $night = playedNight();
    for ($count = 0; $count < 20; $count++) {
        savePlay($night);
    }

    expect(fn () => savePlay($night))->toThrow(ValidationException::class, 'Please wait a minute');

    $this->assertDatabaseCount('game_plays', 20);
});

test('personal history paginates results with the most recent first', function () {
    $night = playedNight();
    $plays = GamePlay::factory()->count(21)->for($night)->sequence(fn ($sequence) => ['game_name' => sprintf('Game %02d', $sequence->index)])->create();
    foreach ($plays as $play) {
        $play->participants()->create(['user_id' => $night->host_id, 'score' => 1, 'is_winner' => true]);
    }

    Livewire::actingAs($night->host)->test('pages::play-history')->assertSee('Game 20')->assertDontSee('Game 00')
        ->call('gotoPage', 2)->assertSee('Game 00')->assertDontSee('Game 20');
});
