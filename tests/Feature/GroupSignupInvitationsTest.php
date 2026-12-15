<?php

use App\Models\Group;
use App\Models\GroupJoinInvitation;
use App\Models\GroupMembership;
use App\Models\User;
use App\Notifications\GroupSignupInvitation;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

test('a host can invite an unregistered email and that player signs up directly into the originating group', function () {
    Notification::fake();
    $group = Group::factory()->create(['name' => 'Saturday Table']);
    $token = '';
    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', ' NEW@EXAMPLE.TEST ')->call('inviteMember')->assertHasNoErrors()->assertSet('inviteEmail', '')
        ->assertSee('Invitation created.')->assertSee('new@example.test');
    Notification::assertSentOnDemand(GroupSignupInvitation::class, function ($notification, $channels, $recipient) use (&$token): bool {
        $token = $notification->token;

        return $channels === ['mail'] && $recipient->routes['mail'] === 'new@example.test';
    });
    $this->assertDatabaseCount('users', 1);
    $this->assertDatabaseCount('group_memberships', 0);
    $this->app['auth']->forgetGuards();
    $this->post(route('logout'));
    $this->get(route('group-invitations.show', $token))->assertOk()->assertSee('Saturday Table')->assertSee('Accept invitation');
    $this->post(route('group-invitations.start', $token))->assertRedirect(route('register'));
    $this->get(route('register'))->assertOk()->assertSee('Saturday Table')->assertSee('new@example.test')->assertSee('automatically join');

    $this->post(route('register.store'), ['name' => 'New Player', 'email' => 'new@example.test', 'password' => 'password', 'password_confirmation' => 'password', 'group_id' => 999999])
        ->assertSessionHasNoErrors()->assertRedirect(route('groups.show', $group));

    $user = User::query()->where('email', 'new@example.test')->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->hasVerifiedEmail())->toBeTrue();
    expect($user->onboarding_step)->toBe(1);
    expect($user->onboarding_track)->toBe('player');
    expect(session('onboarding_group'))->toBe($group->public_code);
    expect($group->memberships()->sole()->user_id)->toBe($user->id);
    expect($group->memberships()->sole()->accepted_at)->not->toBeNull();
    expect(GroupJoinInvitation::query()->sole()->accepted_by)->toBe($user->id);
    $this->get(route('groups.show', $group))->assertOk()->assertSee('You’re in!');
    $this->assertDatabaseCount('friendships', 0);
    $this->assertDatabaseCount('game_night_invitations', 0);
    Notification::assertNotSentTo($user, VerifyEmail::class);
});

test('a recipient who already created an account signs in and joins without registering again', function () {
    $token = str_repeat('a', 64);
    $invitation = GroupJoinInvitation::factory()->create(['email' => 'player@example.test', 'token_hash' => hash('sha256', $token)]);
    $user = User::factory()->unverified()->create(['email' => $invitation->email]);
    $this->post(route('group-invitations.start', $token))->assertRedirect(route('login'));
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('group-invitations.continue', $token));

    $this->get(route('group-invitations.continue', $token))->assertRedirect(route('groups.show', $invitation->group));

    expect($invitation->fresh()->accepted_by)->toBe($user->id);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->assertDatabaseHas('group_memberships', ['group_id' => $invitation->group_id, 'user_id' => $user->id]);
});

test('a signed in recipient explicitly accepts the invitation to join', function () {
    $token = str_repeat('a', 64);
    $user = User::factory()->create();
    $invitation = GroupJoinInvitation::factory()->create(['email' => $user->email, 'token_hash' => hash('sha256', $token)]);

    $this->actingAs($user)->get(route('group-invitations.show', $token))->assertOk()->assertSee('Accept and join group');
    $this->assertDatabaseCount('group_memberships', 0);
    $this->post(route('group-invitations.start', $token))->assertRedirect(route('groups.show', $invitation->group));

    expect($invitation->fresh()->accepted_by)->toBe($user->id);
});

test('a forwarded invitation cannot join or verify a different email account', function () {
    $token = str_repeat('a', 64);
    $invitation = GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token)]);
    $wrongUser = User::factory()->unverified()->create();

    $this->actingAs($wrongUser)->get(route('group-invitations.show', $token))->assertOk()->assertSee('different email');
    $this->post(route('group-invitations.start', $token))->assertSessionHasErrors('email');

    expect($wrongUser->fresh()->hasVerifiedEmail())->toBeFalse();
    expect($invitation->fresh()->accepted_at)->toBeNull();
    $this->assertDatabaseCount('group_memberships', 0);
});

test('invited signup rejects a changed email without creating an account or membership', function () {
    $token = str_repeat('a', 64);
    GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token)]);
    $this->post(route('group-invitations.start', $token))->assertRedirect(route('register'));

    $this->post(route('register.store'), ['name' => 'Wrong Recipient', 'email' => 'wrong@example.test', 'password' => 'password', 'password_confirmation' => 'password'])
        ->assertSessionHasErrors('email');

    $this->assertDatabaseMissing('users', ['email' => 'wrong@example.test']);
    $this->assertDatabaseCount('group_memberships', 0);
});

test('expiry or revocation during signup rolls back account creation with a clear error', function (string $state) {
    $this->freezeTime();
    $token = str_repeat('a', 64);
    $invitation = GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token)]);
    $this->post(route('group-invitations.start', $token))->assertRedirect(route('register'));
    $invitation->{$state === 'expired' ? 'expires_at' : 'revoked_at'} = now();
    $invitation->save();

    $this->post(route('register.store'), ['name' => 'Player', 'email' => $invitation->email, 'password' => 'password', 'password_confirmation' => 'password'])
        ->assertSessionHasErrors('invitation');

    $this->assertDatabaseMissing('users', ['email' => $invitation->email]);
    $this->assertDatabaseCount('group_memberships', 0);
})->with(['expired', 'revoked']);

test('unavailable and unknown links explain the problem without starting signup', function (string $state) {
    $token = str_repeat('a', 64);
    if ($state !== 'unknown') {
        $invitation = GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token), ...match ($state) {
            'expired' => ['expires_at' => now()->subSecond()],
            'revoked' => ['revoked_at' => now()],
            'used' => ['accepted_at' => now()],
            default => [],
        }]);
        if ($state === 'deleted-group') {
            $invitation->group->delete();
        }
    }

    $this->get(route('group-invitations.show', $token))->assertOk()->assertSee('no longer available');
    $this->post(route('group-invitations.start', $token))->assertRedirect(route('group-invitations.show', $token));
    $this->assertDatabaseCount('group_memberships', 0);
})->with(['unknown', 'expired', 'revoked', 'used', 'deleted-group']);

test('continuing a link without first accepting it cannot silently add a signed in user', function () {
    $token = str_repeat('a', 64);
    $user = User::factory()->create();
    GroupJoinInvitation::factory()->create(['email' => $user->email, 'token_hash' => hash('sha256', $token)]);

    $this->actingAs($user)->get(route('group-invitations.continue', $token))->assertRedirect(route('group-invitations.show', $token));

    $this->assertDatabaseCount('group_memberships', 0);
});

test('resending rotates the token and suppresses delivery of the old queued invitation', function () {
    $this->freezeTime();
    Notification::fake();
    $group = Group::factory()->create();
    $notifications = [];
    $page = Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->set('inviteEmail', 'new@example.test')->call('inviteMember')->assertHasNoErrors();
    Notification::assertSentOnDemand(GroupSignupInvitation::class, function ($notification) use (&$notifications): bool {
        $notifications[] = $notification;

        return true;
    });
    $old = $notifications[0];
    $invitation = $group->joinInvitations()->sole();

    $page->call('resendEmailInvitation', $invitation->id)->assertHasNoErrors();

    expect($invitation->fresh()->token_hash)->not->toBe(hash('sha256', $old->token));
    expect($old->shouldSend(new stdClass, 'mail'))->toBeFalse();
    $this->get(route('group-invitations.show', $old->token))->assertSee('no longer available');
    $this->assertDatabaseCount('group_join_invitations', 1);
});

test('revoked links stop working and stale queued emails are skipped', function () {
    $token = str_repeat('a', 64);
    $invitation = GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token)]);
    $notification = new GroupSignupInvitation($invitation, $token);
    expect($notification->shouldSend(new stdClass, 'mail'))->toBeTrue();

    Livewire::actingAs($invitation->group->owner)->test('pages::groups.show', ['group' => $invitation->group])->call('revokeEmailInvitation', $invitation->id)->assertHasNoErrors();

    expect($notification->shouldSend(new stdClass, 'mail'))->toBeFalse();
    $this->get(route('group-invitations.show', $token))->assertSee('no longer available');
});

test('members cannot resend or revoke group email invitations', function (string $action) {
    $member = GroupMembership::factory()->accepted()->create();
    $invitation = GroupJoinInvitation::factory()->for($member->group)->create();

    Livewire::actingAs($member->user)->test('pages::groups.show', ['group' => $member->group])->call($action, $invitation->id)->assertForbidden();

    expect($invitation->fresh()->revoked_at)->toBeNull();
})->with(['resendEmailInvitation', 'revokeEmailInvitation']);

test('owners cannot manage another groups invitation by changing its id', function (string $action) {
    $group = Group::factory()->create();
    $invitation = GroupJoinInvitation::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->call($action, $invitation->id)->assertNotFound();
})->with(['resendEmailInvitation', 'revokeEmailInvitation']);

test('email signup invitations use the same sending rate limit as existing account invitations', function () {
    Notification::fake();
    $group = Group::factory()->create();
    RateLimiter::increment('group-invitations:'.$group->owner_id, 60, 10);

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->set('inviteEmail', 'new@example.test')->call('inviteMember')->assertHasErrors('inviteEmail');

    $this->assertDatabaseCount('group_join_invitations', 0);
    Notification::assertNothingSent();
});

test('duplicate invites do not send another email or create a second invitation', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $page = Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', 'new@example.test')->call('inviteMember')->assertHasNoErrors();

    $page->set('inviteEmail', 'new@example.test')->call('inviteMember')->assertHasErrors('inviteEmail')->assertSee('Use Resend');

    $this->assertDatabaseCount('group_join_invitations', 1);
    Notification::assertSentOnDemandTimes(GroupSignupInvitation::class, 1);
});

test('a used invitation cannot restore membership after the player leaves', function () {
    $token = str_repeat('a', 64);
    $user = User::factory()->create();
    $invitation = GroupJoinInvitation::factory()->create(['email' => $user->email, 'token_hash' => hash('sha256', $token)]);
    $this->actingAs($user)->post(route('group-invitations.start', $token))->assertRedirect(route('groups.show', $invitation->group));
    $invitation->group->memberships()->delete();

    $this->post(route('group-invitations.start', $token))->assertSessionHasErrors('invitation');

    $this->assertDatabaseCount('group_memberships', 0);
});

test('an invitation cannot be accepted after its sender stops owning the group', function () {
    $token = str_repeat('a', 64);
    $invitation = GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token)]);
    $group = $invitation->group;
    $group->owner_id = User::factory()->create()->id;
    $group->save();

    $this->get(route('group-invitations.show', $token))->assertSee('no longer available');
    $this->post(route('group-invitations.start', $token))->assertSessionHasErrors('invitation');

    $this->assertDatabaseCount('group_memberships', 0);
});

test('registration shows an expired invitation clearly instead of offering a signup that cannot join', function () {
    $this->freezeTime();
    $token = str_repeat('a', 64);
    GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token)]);
    $this->post(route('group-invitations.start', $token))->assertRedirect(route('register'));
    $this->travel(8)->days();

    $this->get(route('register'))->assertOk()->assertSee('no longer available')->assertSee('Ask the host to resend')
        ->assertDontSee('register-user-button');
});

test('new recipients receive a useful warning when registration is disabled', function () {
    $token = str_repeat('a', 64);
    GroupJoinInvitation::factory()->create(['token_hash' => hash('sha256', $token)]);
    config(['fortify.features' => []]);

    $this->post(route('group-invitations.start', $token))->assertSessionHasErrors('invitation');

    $this->assertDatabaseCount('group_memberships', 0);
});

test('invitation emails explain signup contain the join link and escape group content', function () {
    $token = str_repeat('a', 64);
    $group = Group::factory()->create(['name' => '<script>group()</script>']);
    $invitation = GroupJoinInvitation::factory()->for($group)->create(['token_hash' => hash('sha256', $token)]);
    $notification = new GroupSignupInvitation($invitation, $token);
    $message = $notification->toMail(new stdClass);

    expect($message->actionUrl)->toBe(route('group-invitations.show', $token));
    expect((string) $message->render())->toContain('create one and automatically join', $invitation->expires_at->utc()->format('M j, Y · g:i A').' UTC', '&lt;script&gt;')->not->toContain('<script>');
});

test('pending recipient emails are only visible to the group owner', function () {
    $member = GroupMembership::factory()->accepted()->create();
    $invitation = GroupJoinInvitation::factory()->for($member->group)->create(['email' => 'private-recipient@example.test']);

    $this->actingAs($member->user)->get(route('groups.show', $member->group))->assertOk()->assertDontSee($invitation->email)->assertDontSee($invitation->token_hash);
    $this->actingAs($member->group->owner)->get(route('groups.show', $member->group))->assertOk()->assertSee($invitation->email)->assertDontSee($invitation->token_hash);
});
