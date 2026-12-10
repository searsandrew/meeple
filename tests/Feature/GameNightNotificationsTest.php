<?php

use App\Actions\SendGameNightReminders;
use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\GameNightReminder;
use App\Models\GameNightSeries;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use App\Notifications\GameNightChanged;
use App\Notifications\GameNightReminderDue;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 12:00:00');
});

function notificationGuest(GameNight $night, RsvpStatus $status = RsvpStatus::Going): GameNightInvitation
{
    $membership = GroupMembership::factory()->for($night->group)->accepted()->create();

    return GameNightInvitation::factory()->for($night)->for($membership->user)->create(['status' => $status]);
}

function reminderNight(): GameNight
{
    return GameNight::factory()->create(['starts_at' => '2026-12-11 12:00:00', 'ends_at' => '2026-12-11 16:00:00']);
}

test('notification preferences are enabled by default and users may change only their own settings', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.notifications')->assertSet('emailReminders', true)->assertSet('emailUpdates', true)
        ->set('emailReminders', false)->set('emailUpdates', false)->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('users', ['id' => $user->id, 'email_game_night_reminders' => false, 'email_game_night_updates' => false]);
    $this->assertDatabaseHas('users', ['id' => $other->id, 'email_game_night_reminders' => true, 'email_game_night_updates' => true]);
});

test('notification settings require sign in and verification', function () {
    $this->get(route('notifications.edit'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('notifications.edit'))->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->create())->get(route('notifications.edit'))->assertOk()->assertSee('24-hour game night reminders');
});

test('24 hour reminders are queued once for the host and confirmed guests', function () {
    Notification::fake();
    $night = reminderNight();
    $guest = notificationGuest($night);
    $reminders = app(SendGameNightReminders::class);

    $reminders->send($night);
    $reminders->send($night);

    $this->assertDatabaseCount('game_night_reminders', 2);
    Notification::assertSentToTimes($night->host, GameNightReminderDue::class, 1);
    Notification::assertSentToTimes($guest->user, GameNightReminderDue::class, 1);
});

test('reminders are not sent outside the 24 hour window or for canceled events', function (string $state) {
    Notification::fake();
    $night = reminderNight();
    if ($state === 'too early') {
        $night->update(['starts_at' => now()->addHours(24)->addSecond()]);
    } elseif ($state === 'started') {
        $night->update(['starts_at' => now()]);
    } else {
        $night->update(['canceled_at' => now()]);
    }

    app(SendGameNightReminders::class)->send($night);

    $this->assertDatabaseCount('game_night_reminders', 0);
    Notification::assertNothingSent();
})->with(['too early', 'started', 'canceled']);

test('reminders exclude guests who are unconfirmed declined waitlisted offered expired or revoked', function (RsvpStatus $status) {
    Notification::fake();
    $night = reminderNight();
    $guest = notificationGuest($night, $status);

    app(SendGameNightReminders::class)->send($night);

    $this->assertDatabaseMissing('game_night_reminders', ['user_id' => $guest->user_id]);
    Notification::assertNotSentTo($guest->user, GameNightReminderDue::class);
    Notification::assertSentTo($night->host, GameNightReminderDue::class);
})->with([RsvpStatus::Invited, RsvpStatus::Declined, RsvpStatus::Waitlisted, RsvpStatus::Offered, RsvpStatus::Expired, RsvpStatus::Revoked]);

test('late confirmations receive a reminder on the next scheduler run', function () {
    Notification::fake();
    $night = reminderNight();
    $guest = notificationGuest($night, RsvpStatus::Invited);
    $this->artisan('game-nights:send-reminders')->assertSuccessful();
    $this->travel(3)->hours();
    $guest->update(['status' => RsvpStatus::Going]);

    $this->artisan('game-nights:send-reminders')->assertSuccessful();

    Notification::assertSentToTimes($guest->user, GameNightReminderDue::class, 1);
    Notification::assertSentToTimes($night->host, GameNightReminderDue::class, 1);
});

test('reminder opt outs and former members do not receive reminder emails', function () {
    Notification::fake();
    $night = reminderNight();
    $guest = notificationGuest($night);
    $former = notificationGuest($night);
    $guest->user->forceFill(['email_game_night_reminders' => false])->save();
    $night->host->forceFill(['email_game_night_reminders' => false])->save();
    $night->group->memberships()->where('user_id', $former->user_id)->delete();

    app(SendGameNightReminders::class)->send($night);

    Notification::assertNothingSent();
    $this->assertDatabaseCount('game_night_reminders', 0);
});

test('queued reminders are skipped when attendance or event details become ineligible', function (string $state) {
    $night = reminderNight();
    $guest = notificationGuest($night);
    $reminder = GameNightReminder::factory()->for($night)->for($guest->user, 'user')->create();
    $notification = new GameNightReminderDue($reminder->id);
    match ($state) {
        'declined' => $guest->update(['status' => RsvpStatus::Declined]),
        'revoked' => $guest->update(['status' => RsvpStatus::Revoked]),
        'canceled' => $night->update(['canceled_at' => now()]),
        'moved' => $night->update(['starts_at' => now()->addHours(30)]),
        'opted out' => $guest->user->forceFill(['email_game_night_reminders' => false])->save(),
        'started' => $this->travel(24)->hours(),
        'removed' => $night->group->memberships()->where('user_id', $guest->user_id)->delete(),
    };

    expect($notification->shouldSend($guest->user, 'mail'))->toBeFalse();
})->with(['declined', 'revoked', 'canceled', 'moved', 'opted out', 'started', 'removed']);

test('a moved event can have a new reminder without reusing a stale one', function () {
    Notification::fake();
    $night = reminderNight();
    $guest = notificationGuest($night);
    $reminders = app(SendGameNightReminders::class);
    $reminders->send($night);
    $old = new GameNightReminderDue($night->reminders()->where('user_id', $guest->user_id)->sole()->id);
    $night->update(['starts_at' => now()->addHours(23)]);

    $reminders->send($night);

    $this->assertDatabaseCount('game_night_reminders', 4);
    Notification::assertSentToTimes($guest->user, GameNightReminderDue::class, 2);
    expect($old->shouldSend($guest->user, 'mail'))->toBeFalse();
});

test('reminder mail includes current details and a private calendar attachment', function () {
    $night = reminderNight();
    $guest = notificationGuest($night);
    $reminder = GameNightReminder::factory()->for($night)->for($guest->user, 'user')->create();
    $notification = new GameNightReminderDue($reminder->id);

    expect($notification->shouldSend($guest->user, 'mail'))->toBeTrue();
    $mail = $notification->toMail($guest->user);
    expect($mail->rawAttachments[0]['data'])->toContain('UID:'.$night->calendar_uid.'@meeple', 'DTSTART:20261211T120000Z');
    expect((string) $mail->render())->toContain('6:00 AM', 'America/Chicago', 'The game room');
});

test('changes notify invited guests with all response states except revoked', function (RsvpStatus $status) {
    Notification::fake();
    $night = GameNight::factory()->create();
    $guest = notificationGuest($night, $status);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.location', 'New venue')->call('save')->assertHasNoErrors();

    Notification::assertSentTo($guest->user, GameNightChanged::class, fn (GameNightChanged $notification): bool => ! $notification->canceled && $notification->versions === [$night->id => 1]);
    Notification::assertNotSentTo($night->host, GameNightChanged::class);
})->with([RsvpStatus::Invited, RsvpStatus::Going, RsvpStatus::Declined, RsvpStatus::Waitlisted, RsvpStatus::Offered, RsvpStatus::Expired]);

test('revoked and opted out guests do not receive event updates', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    notificationGuest($night, RsvpStatus::Revoked);
    $optedOut = notificationGuest($night);
    $optedOut->user->forceFill(['email_game_night_updates' => false])->save();

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.games', 'A different game')->call('save')->assertHasNoErrors();

    Notification::assertNothingSent();
});

test('saving unchanged details does not notify guests or advance the calendar version', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    notificationGuest($night);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])->call('save')->assertHasNoErrors();

    Notification::assertNothingSent();
    expect($night->fresh()->calendar_sequence)->toBe(0);
});

test('changes to all relevant event details produce updates', function (string $field, mixed $value) {
    Notification::fake();
    $night = GameNight::factory()->create();
    $guest = notificationGuest($night);

    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])
        ->set('form.'.$field, $value)->call('save')->assertHasNoErrors();

    Notification::assertSentTo($guest->user, GameNightChanged::class);
})->with([
    'title' => ['title', 'A new title'],
    'date' => ['date', '2027-02-20'],
    'time' => ['startTime', '11:00'],
    'end time' => ['endTime', '21:00'],
    'games' => ['games', 'A new game'],
    'description' => ['description', 'New details'],
    'seats' => ['capacity', 10],
    'timezone' => ['timezone', 'America/New_York'],
]);

test('series updates send one combined email per guest and preserve customized dates', function () {
    Notification::fake();
    $first = GameNight::factory()->for(GameNightSeries::factory(), 'series')->create();
    $second = GameNight::factory()->for($first->group)->for($first->host, 'host')->for($first->series, 'series')->create(['scheduled_date' => '2027-02-20']);
    $custom = GameNight::factory()->for($first->group)->for($first->host, 'host')->for($first->series, 'series')->create(['scheduled_date' => '2027-03-20', 'is_exception' => true]);
    $guest = notificationGuest($first);
    GameNightInvitation::factory()->for($second)->for($guest->user)->create();
    GameNightInvitation::factory()->for($custom)->for($guest->user)->create();

    Livewire::actingAs($first->host)->test('pages::game-nights.edit', ['gameNight' => $first])
        ->set('scope', 'future')->set('form.location', 'New venue')->call('save')->assertHasNoErrors();

    Notification::assertSentTo($guest->user, GameNightChanged::class, fn (GameNightChanged $notification): bool => $notification->versions === [$first->id => 1, $second->id => 1]);
    Notification::assertSentTimes(GameNightChanged::class, 1);
    expect($custom->fresh()->calendar_sequence)->toBe(0);
});

test('canceling a single date emails guests with a cancellation calendar file', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    $guest = notificationGuest($night);

    Livewire::actingAs($night->host)->test('pages::game-nights.show', ['gameNight' => $night])->call('cancel')->assertHasNoErrors();

    Notification::assertSentTo($guest->user, GameNightChanged::class, function (GameNightChanged $notification) use ($guest): bool {
        $mail = $notification->toMail($guest->user);

        return $notification->canceled && str_contains($mail->rawAttachments[0]['data'], 'STATUS:CANCELLED');
    });
});

test('future cancellations send a combined email including customized occurrences', function () {
    Notification::fake();
    $first = GameNight::factory()->for(GameNightSeries::factory(), 'series')->create();
    $second = GameNight::factory()->for($first->group)->for($first->host, 'host')->for($first->series, 'series')->create(['scheduled_date' => '2027-02-20', 'is_exception' => true]);
    $guest = notificationGuest($first);
    GameNightInvitation::factory()->for($second)->for($guest->user)->create();

    Livewire::actingAs($first->host)->test('pages::game-nights.show', ['gameNight' => $first])
        ->set('scope', 'future')->call('cancel')->assertHasNoErrors();

    Notification::assertSentTo($guest->user, GameNightChanged::class, fn (GameNightChanged $notification): bool => $notification->canceled && count($notification->versions) === 2);
    Notification::assertSentTimes(GameNightChanged::class, 1);
});

test('old queued update messages are skipped after a newer revision or cancellation', function () {
    Notification::fake();
    $night = GameNight::factory()->create();
    $guest = notificationGuest($night);
    Livewire::actingAs($night->host)->test('pages::game-nights.edit', ['gameNight' => $night])->set('form.location', 'New venue')->call('save')->assertHasNoErrors();
    $old = new GameNightChanged([$night->id => 1], false);
    expect($old->shouldSend($guest->user, 'mail'))->toBeTrue();

    Livewire::actingAs($night->host)->test('pages::game-nights.show', ['gameNight' => $night])->call('cancel')->assertHasNoErrors();

    expect($old->shouldSend($guest->user, 'mail'))->toBeFalse();
    expect((new GameNightChanged([$night->id => 2], true))->shouldSend($guest->user, 'mail'))->toBeTrue();
});

test('queued change messages respect current preferences and group membership', function () {
    $night = GameNight::factory()->create();
    $guest = notificationGuest($night);
    $notification = new GameNightChanged([$night->id => 0], false);
    $guest->user->forceFill(['email_game_night_updates' => false])->save();
    expect($notification->shouldSend($guest->user, 'mail'))->toBeFalse();
    $guest->user->forceFill(['email_game_night_updates' => true])->save();
    $night->group->memberships()->where('user_id', $guest->user_id)->delete();

    expect($notification->shouldSend($guest->user, 'mail'))->toBeFalse();
});

test('failed series edits do not queue change notifications or advance calendar versions', function () {
    Notification::fake();
    $first = GameNight::factory()->for(GameNightSeries::factory(), 'series')->create(['capacity' => 3]);
    $second = GameNight::factory()->for($first->group)->for($first->host, 'host')->for($first->series, 'series')->create(['scheduled_date' => '2027-02-20', 'capacity' => 3]);
    notificationGuest($first, RsvpStatus::Invited);
    notificationGuest($second);

    Livewire::actingAs($first->host)->test('pages::game-nights.edit', ['gameNight' => $first])
        ->set('scope', 'future')->set('form.capacity', 1)->call('save')->assertHasErrors(['form.capacity']);

    Notification::assertNothingSent();
    expect($first->fresh()->calendar_sequence)->toBe(0);
    expect($second->fresh()->calendar_sequence)->toBe(0);
});

test('event email content escapes titles locations and game names', function () {
    $night = reminderNight();
    $night->update(['title' => '<script>title()</script>', 'location' => '<script>location()</script>', 'games' => '<script>games()</script>']);
    $guest = notificationGuest($night);

    $mail = (new GameNightChanged([$night->id => 0], false))->toMail($guest->user)->render();

    expect((string) $mail)->toContain('&lt;script&gt;')->not->toContain('<script>');
});
