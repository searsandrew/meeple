<?php

use App\Actions\AdministerGameNights;
use App\Actions\GroupPlayStats;
use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\GameNightReminder;
use App\Models\GameNightSeries;
use App\Models\GamePlay;
use App\Models\GamePlayParticipant;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\Scorecard;
use App\Models\User;
use App\Notifications\GameNightInvited;
use App\Notifications\GameNightReminderDue;
use App\Notifications\WaitlistSeatOffered;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-16 18:00:00');
});

test('a host can remove all planned games for one future date without changing its siblings or collection', function () {
    $series = GameNightSeries::factory()->create();
    $night = GameNight::factory()->for($series, 'series')->create(['starts_at' => now()->addDay(), 'games' => 'Other game']);
    $sibling = GameNight::factory()->for($series, 'series')->create(['starts_at' => now()->addDays(2), 'scheduled_date' => '2026-12-18', 'group_id' => $night->group_id, 'host_id' => $night->host_id]);
    $game = Game::factory()->create();
    $night->selectedGames()->attach($game);
    $sibling->selectedGames()->attach($game);
    $night->host->collectionGames()->attach($game, ['manually_owned' => true]);

    Livewire::actingAs($night->host)->test('game-night-games', ['gameNight' => $night])->call('beginEditing')
        ->set('gameIds', [])->set('games', '')->call('save')->assertHasNoErrors()->assertSet('editing', false);

    expect($night->fresh()->selectedGames)->toHaveCount(0);
    expect($night->fresh()->games)->toBe('');
    expect($night->fresh()->is_exception)->toBeTrue();
    expect($sibling->fresh()->selectedGames->modelKeys())->toBe([$game->id]);
    expect($night->host->collectionGames()->whereKey($game->id)->exists())->toBeTrue();
});

test('games lock at the event start until an admin explicitly reopens and can relock editing', function () {
    $night = GameNight::factory()->create(['starts_at' => now()]);
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($night->host)->test('game-night-games', ['gameNight' => $night]);
    $page->call('beginEditing')->assertForbidden();

    app(AdministerGameNights::class)->run($admin, $night->id, 'unlock', 'Host needs to correct the plan');

    $page = Livewire::actingAs($night->host)->test('game-night-games', ['gameNight' => $night])->call('beginEditing')->set('games', 'New game')->call('save')->assertHasNoErrors();
    expect($night->fresh()->games)->toBe('New game');
    $this->assertDatabaseHas('admin_audit_logs', ['actor_id' => $admin->id, 'action' => 'game_night_unlock']);
    $this->assertDatabaseHas('admin_audit_logs', ['actor_id' => $night->host_id, 'action' => 'game_night_games_changed']);
    app(AdministerGameNights::class)->run($admin, $night->id, 'relock', 'Correction is now complete');
    Livewire::actingAs($night->host)->test('game-night-games', ['gameNight' => $night])->call('beginEditing')->assertForbidden();
});

test('an already open game editor cannot save after the start time without an override', function () {
    $night = GameNight::factory()->create(['starts_at' => now()->addMinute(), 'games' => 'Original']);
    $page = Livewire::actingAs($night->host)->test('game-night-games', ['gameNight' => $night])->call('beginEditing')->set('games', 'Changed');
    $this->travel(2)->minutes();

    $page->call('save')->assertForbidden();

    expect($night->fresh()->games)->toBe('Original');
});

test('a member who is not the host cannot edit games even with an admin override', function () {
    $night = GameNight::factory()->create(['games_editing_unlocked' => true]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create()->user;

    Livewire::actingAs($member)->test('game-night-games', ['gameNight' => $night])->call('beginEditing')->assertForbidden();
});

test('an admin override cannot remove a game used in a score sheet or a play record', function (string $record) {
    $game = Game::factory()->create(['name' => 'Cascadia']);
    $night = GameNight::factory()->create(['starts_at' => now()->subHour(), 'games_editing_unlocked' => true]);
    $night->selectedGames()->attach($game);
    if ($record === 'sheet') {
        Scorecard::factory()->for($night, 'gameNight')->create(['game_name' => $game->name, 'game_id' => $game->id]);
    } else {
        GamePlay::factory()->for($night, 'gameNight')->create(['game_name' => 'Recorded edition', 'game_id' => $game->id]);
    }

    Livewire::actingAs($night->host)->test('game-night-games', ['gameNight' => $night])->call('beginEditing')
        ->set('gameIds', [])->call('save')->assertHasErrors('gameIds');

    expect($night->fresh()->selectedGames->modelKeys())->toBe([$game->id]);
})->with(['sheet', 'play']);

test('manual game names already used for scoring remain protected', function () {
    $night = GameNight::factory()->create(['starts_at' => now()->subHour(), 'games_editing_unlocked' => true, 'games' => "Cascadia\nAnother game"]);
    Scorecard::factory()->for($night, 'gameNight')->create(['game_name' => 'Cascadia']);

    Livewire::actingAs($night->host)->test('game-night-games', ['gameNight' => $night])->call('beginEditing')
        ->set('games', 'Another game')->call('save')->assertHasErrors('gameIds');

    expect($night->fresh()->games)->toBe("Cascadia\nAnother game");
});

test('admin removal soft deletes a date while retaining its linked records and audit snapshot', function () {
    $admin = User::factory()->admin()->create();
    $night = GameNight::factory()->create(['canceled_at' => now(), 'title' => 'Remove this date']);
    $card = Scorecard::factory()->for($night, 'gameNight')->create();
    $play = GamePlay::factory()->for($night, 'gameNight')->create();
    GamePlayParticipant::factory()->for($play, 'gamePlay')->create(['user_id' => $night->host_id]);

    Livewire::actingAs($admin)->test('admin-game-nights')->call('selectNight', $night->id)->set('reason', 'Duplicate date created by mistake')->call('execute', 'remove')->assertHasNoErrors();

    $this->assertSoftDeleted($night);
    $this->assertModelExists($card);
    $this->assertModelExists($play);
    $log = AdminAuditLog::query()->sole();
    expect($log->details['game_night_id'])->toBe($night->id);
    expect($log->details['title'])->toBe('Remove this date');
    expect($log->actor_id)->toBe($admin->id);
    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertNotFound();
    $this->get(route('scorecards.show', $card))->assertNotFound();
    $this->get(route('game-nights.calendar', $night))->assertNotFound();
    $this->get(route('plays.index'))->assertOk()->assertDontSee($play->game_name);
    expect(app(GroupPlayStats::class)->query($night->group, $night->host, ['game' => '', 'player' => '', 'from' => '', 'to' => ''])->count())->toBe(0);
    Livewire::actingAs($admin)->test('pages::admin')->set('workspace', 'activity')->assertSee('Remove this date')->assertSee('Duplicate date created by mistake');
});

test('admin commands require a meaningful audit reason before making any change', function () {
    $night = GameNight::factory()->create();

    Livewire::actingAs(User::factory()->admin()->create())->test('admin-game-nights')->call('selectNight', $night->id)->call('execute', 'remove')->assertHasErrors('reason');

    $this->assertNotSoftDeleted($night);
    $this->assertDatabaseCount('admin_audit_logs', 0);
});

test('ordinary users cannot invoke game-night support commands', function () {
    Livewire::actingAs(User::factory()->create())->test('admin-game-nights')->assertForbidden();
});

test('removal suppresses queued invitations reminders and seat offers for the removed date', function () {
    $night = GameNight::factory()->create(['starts_at' => now()->addHours(2)]);
    $member = GroupMembership::factory()->for($night->group)->accepted()->create()->user;
    $invitation = $night->invitations()->create(['user_id' => $member->id, 'status' => RsvpStatus::Offered, 'offer_token' => 'held-seat', 'offer_expires_at' => now()->addHour()]);
    $reminder = GameNightReminder::factory()->for($night, 'gameNight')->create(['user_id' => $member->id]);

    app(AdministerGameNights::class)->run(User::factory()->admin()->create(), $night->id, 'remove', 'Created the wrong game night');

    expect($invitation->fresh()->offer_token)->toBeNull();
    expect((new WaitlistSeatOffered($invitation->id, 'held-seat'))->shouldSend($member, 'mail'))->toBeFalse();
    expect((new GameNightInvited([$invitation->id]))->shouldSend($member, 'mail'))->toBeFalse();
    expect((new GameNightReminderDue($reminder->id))->shouldSend($member, 'mail'))->toBeFalse();
});

test('admin removal of a repeated date leaves other dates and their games intact', function () {
    $series = GameNightSeries::factory()->create();
    $night = GameNight::factory()->for($series, 'series')->create();
    $sibling = GameNight::factory()->for($series, 'series')->create(['scheduled_date' => '2027-02-20']);

    app(AdministerGameNights::class)->run(User::factory()->admin()->create(), $night->id, 'remove', 'Only this date was duplicated');

    $this->assertSoftDeleted($night);
    $this->assertNotSoftDeleted($sibling);
    expect(GameNight::query()->where('series_id', $series->id)->pluck('id')->all())->toBe([$sibling->id]);
});

test('admin service rejects nonadmins independently of the support page', function () {
    $night = GameNight::factory()->create();

    expect(fn () => app(AdministerGameNights::class)->run($night->host, $night->id, 'remove', 'Trying a direct support command'))->toThrow(AuthorizationException::class);

    $this->assertNotSoftDeleted($night);
    $this->assertDatabaseCount('admin_audit_logs', 0);
});
