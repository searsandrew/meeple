<?php

use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\GameNightReminder;
use App\Models\Group;
use App\Models\GroupJoinInvitation;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use App\Notifications\GameNightChanged;
use App\Notifications\GameNightInvited;
use App\Notifications\GameNightReminderDue;
use App\Notifications\GroupInvitation;
use App\Notifications\GroupMemberAdded;
use App\Notifications\WaitlistSeatOffered;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

test('an invited signup can find the originating group night and RSVP without another invitation', function (bool $full) {
    $this->freezeTime();
    $group = Group::factory()->create();
    $night = GameNight::factory()->for($group)->create(['open_to_group' => true, 'capacity' => $full ? 1 : 2]);
    $token = str_repeat('a', 64);
    $invitation = GroupJoinInvitation::factory()->for($group)->create(['token_hash' => hash('sha256', $token)]);

    $this->post(route('group-invitations.start', $token))->assertRedirect(route('register'));
    $this->post(route('register.store'), ['name' => 'Invited Player', 'email' => $invitation->email, 'password' => 'password', 'password_confirmation' => 'password'])
        ->assertSessionHasNoErrors()->assertRedirect(route('groups.show', $group));
    $user = User::query()->where('email', $invitation->email)->sole();
    $this->get(route('groups.show', $group))->assertOk()->assertSee('You’re in!')->assertSee($night->title)->assertSee('View night &amp; RSVP', false)
        ->assertSee(route('game-nights.show', $night), false);
    expect($night->invitations()->count())->toBe(0);

    Livewire::actingAs($user)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'rsvp'])
        ->assertSee($full ? 'Join waitlist' : 'Reserve my seat')
        ->call('respond', 'attend')->assertHasNoErrors()
        ->assertSee($full ? 'Waitlist #1' : 'Your seat is reserved.');

    $this->assertDatabaseHas('game_night_invitations', ['game_night_id' => $night->id, 'user_id' => $user->id, 'status' => ($full ? RsvpStatus::Waitlisted : RsvpStatus::Going)->value]);
})->with(['seat available' => false, 'full table' => true]);

test('group upcoming nights show seats and RSVP states without unrelated past or canceled dates', function () {
    $this->freezeTime();
    $member = GroupMembership::factory()->accepted()->create();
    $group = $member->group;
    $night = GameNight::factory()->for($group)->create(['title' => 'Open table', 'open_to_group' => true, 'capacity' => 3]);
    GameNightInvitation::factory()->for($night)->for($member->user)->create(['status' => RsvpStatus::Going]);
    GameNight::factory()->for($group)->canceled()->create(['title' => 'Canceled table']);
    GameNight::factory()->for($group)->create(['title' => 'Past table', 'starts_at' => now()->subDay()]);
    GameNight::factory()->create(['title' => 'Another group secret']);
    GameNight::factory()->for($group)->create(['title' => 'Invite only table']);

    $this->actingAs($member->user)->get(route('groups.show', $group))->assertOk()
        ->assertSee('Open table')->assertSee('1 seat available')->assertSee('Going')->assertSee('Invite only table')->assertSee('Not invited')
        ->assertDontSee('Canceled table')->assertDontSee('Past table')->assertDontSee('Another group secret');
});

test('group upcoming nights can be paged beyond the first six dates', function () {
    $this->freezeTime();
    $group = Group::factory()->create();
    foreach (range(1, 7) as $day) {
        GameNight::factory()->for($group)->create(['title' => 'Night '.$day, 'starts_at' => now()->addDays($day)]);
    }

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->assertSee('Night 1')->assertDontSee('Night 7')
        ->call('setPage', 2, 'nightsPage')->assertSee('Night 7')->assertDontSee('Night 1');
});

test('an emailed event link returns a signed out player to the RSVP page after login', function () {
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $invitation = GameNightInvitation::factory()->for($night)->for($member->user)->create();
    $url = (new GameNightInvited([$invitation->id]))->toMail($member->user)->actionUrl;

    $this->get($url)->assertRedirect(route('login'));
    $this->get(route('login'))->assertOk()->assertSee('Sign in to continue where you left off.');
    $this->post(route('login.store'), ['email' => $member->user->email, 'password' => 'password'])->assertRedirect($url);
    $this->get($url)->assertOk()->assertSee('Reserve my seat');
    expect($invitation->fresh()->status)->toBe(RsvpStatus::Invited);
});

test('notification preferences show lasting confirmation and clear it when changed', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.notifications')
        ->assertSee('Always sent')->assertSee($user->email)->assertSee('Account security')
        ->set('emailReminders', false)->set('emailUpdates', false)->call('save')
        ->assertHasNoErrors()->assertSet('saved', true)->assertSee('Notification preferences saved.')
        ->set('emailReminders', true)->assertSet('saved', false)->assertSee('You have unsaved changes.');

    expect($user->fresh()->email_game_night_reminders)->toBeFalse();
    expect($user->fresh()->email_game_night_updates)->toBeFalse();
});

test('host invitation feedback distinguishes queued emails from duplicate invitations', function () {
    Notification::fake([GameNightInvited::class]);
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($night->host)->test('game-night-attendance', ['gameNight' => $night, 'panel' => 'manage'])
        ->call('invite')->assertHasNoErrors()->assertSee('1 date invitation created. Email notifications are queued.')
        ->call('invite')->assertHasNoErrors()->assertSee('No new invitations were created.');

    Notification::assertSentToTimes($member->user, GameNightInvited::class, 1);
    expect($night->invitations()->count())->toBe(1);
});

test('registered user emails link to preferences and their intended destination', function (string $type) {
    $this->freezeTime();
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    $invitation = GameNightInvitation::factory()->for($night)->for($member->user)->create();
    $notification = match ($type) {
        'invited' => new GameNightInvited([$invitation->id]),
        'offered' => new WaitlistSeatOffered($invitation->id, 'token'),
        'updated' => new GameNightChanged([$night->id => 0], false),
        'canceled' => new GameNightChanged([$night->id => 0], true),
        'reminder' => new GameNightReminderDue(GameNightReminder::factory()->for($night)->for($member->user, 'user')->create()->id),
        'group invited' => new GroupInvitation($member),
        'group added' => new GroupMemberAdded($member),
    };
    if ($type === 'canceled') {
        $night->update(['canceled_at' => now()]);
    }
    if ($type === 'offered') {
        $invitation->update(['status' => RsvpStatus::Offered, 'offer_expires_at' => now()->addHours(24)]);
    }
    $mail = $notification->toMail($member->user);
    $destination = match ($type) {
        'group invited' => route('groups.index'),
        'group added' => route('groups.show', $night->group),
        default => route('game-nights.show', $night),
    };

    expect($mail->actionUrl)->toBe($destination);
    expect((string) $mail->render())->toContain('href="'.route('notifications.edit').'"');
})->with(['invited', 'offered', 'updated', 'canceled', 'reminder', 'group invited', 'group added']);
