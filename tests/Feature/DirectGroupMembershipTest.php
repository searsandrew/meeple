<?php

use App\Actions\InviteGroupMember;
use App\Models\Friendship;
use App\Models\GameNight;
use App\Models\Group;
use App\Models\GroupJoinInvitation;
use App\Models\GroupMembership;
use App\Models\User;
use App\Notifications\GroupInvitation;
use App\Notifications\GroupMemberAdded;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

test('an accepted friend joins immediately and can RSVP to open nights without being assigned a seat', function (bool $ownerRequestedFriendship) {
    $this->freezeTime();
    Notification::fake();
    $group = Group::factory()->create();
    $friend = User::factory()->create();
    $friendship = Friendship::factory()->accepted()->create([
        'user_id' => $group->owner_id, 'friend_id' => $friend->id,
        'requested_by' => $ownerRequestedFriendship ? $group->owner_id : $friend->id,
    ]);
    $openNight = GameNight::factory()->for($group)->create(['open_to_group' => true]);
    $privateNight = GameNight::factory()->for($group)->create();

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('friendId', (string) $friend->id)->call('addFriend')->assertHasNoErrors()->assertSet('friendId', '')
        ->assertSee('Friend added. They can access the group now.');

    $this->assertDatabaseHas('group_memberships', ['group_id' => $group->id, 'user_id' => $friend->id, 'accepted_at' => now()]);
    expect($friendship->fresh()->accepted_at)->not->toBeNull();
    expect(Gate::forUser($friend)->allows('respond', $openNight))->toBeTrue();
    expect(Gate::forUser($friend)->allows('respond', $privateNight))->toBeFalse();
    $this->assertDatabaseCount('game_night_invitations', 0);
    $this->actingAs($friend)->get(route('groups.show', $group))->assertOk()->assertSee('Leave group');
    Notification::assertSentToTimes($friend, GroupMemberAdded::class, 1);
    Notification::assertNotSentTo($friend, GroupInvitation::class);
})->with([true, false]);

test('using an accepted friends email also adds them directly instead of requiring another acceptance', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $friend = User::factory()->create(['email' => 'friend@example.test']);
    Friendship::factory()->accepted()->create(['user_id' => $group->owner_id, 'friend_id' => $friend->id]);

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', ' FRIEND@EXAMPLE.TEST ')->call('inviteMember')->assertHasNoErrors()->assertSet('inviteEmail', '')
        ->assertSee('Friend added. They can access the group now.');

    expect($group->memberships()->sole()->accepted_at)->not->toBeNull();
    Notification::assertSentTo($friend, GroupMemberAdded::class);
    Notification::assertNotSentTo($friend, GroupInvitation::class);
});

test('other registered users still receive pending invitations and must accept them', function (string $friendshipState) {
    Notification::fake();
    $group = Group::factory()->create();
    $user = User::factory()->create();
    if ($friendshipState !== 'none') {
        Friendship::factory()->create(['user_id' => $group->owner_id, 'friend_id' => $user->id, 'accepted_at' => $friendshipState === 'unverified' ? now() : null]);
    }
    if ($friendshipState === 'unverified') {
        $user->email_verified_at = null;
        $user->save();
    }

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', $user->email)->call('inviteMember')->assertHasNoErrors()->assertSee('Invitation created. Their email is queued with a link to sign up or sign in and join this group.');

    expect($group->memberships()->sole()->accepted_at)->toBeNull();
    expect(Gate::forUser($user)->allows('view', $group))->toBeFalse();
    Notification::assertSentTo($user, GroupInvitation::class);
    Notification::assertNotSentTo($user, GroupMemberAdded::class);
})->with(['none', 'pending', 'unverified']);

test('repeat submissions cannot add a friend or send their added notification twice', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $friend = User::factory()->create();
    Friendship::factory()->accepted()->create(['user_id' => $group->owner_id, 'friend_id' => $friend->id]);
    $page = Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group]);
    $page->set('friendId', (string) $friend->id)->call('addFriend')->assertHasNoErrors();

    $page->set('friendId', (string) $friend->id)->call('addFriend')->assertHasErrors('friendId')
        ->assertSee('This player wasn’t added or invited')->assertSet('inviteFeedback', '');

    $this->assertDatabaseCount('group_memberships', 1);
    Notification::assertSentToTimes($friend, GroupMemberAdded::class, 1);
});

test('email failures keep the form open retain the input and show a prominent error', function (string $failure) {
    Notification::fake();
    $group = Group::factory()->create();
    $email = 'missing@example.test';
    if ($failure === 'duplicate-link') {
        GroupJoinInvitation::factory()->for($group)->create(['email' => $email]);
    } elseif ($failure === 'duplicate') {
        $email = GroupMembership::factory()->for($group)->create()->user->email;
    } elseif ($failure === 'rate-limited') {
        RateLimiter::increment('group-invitations:'.$group->owner_id, 60, 10);
    } elseif ($failure === 'invalid') {
        $email = 'not-an-email';
    }

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', $email)->call('inviteMember')->assertHasErrors('inviteEmail')
        ->assertSet('emailInviteOpen', true)->assertSet('inviteEmail', $email)->assertSet('inviteFeedback', '')
        ->assertSee('This player wasn’t added or invited')->assertSee('Email address')->assertSee('Send invitation');

    Notification::assertNothingSent();
})->with(['duplicate-link', 'duplicate', 'rate-limited', 'invalid']);

test('correcting a failed email clears the warning only after a successful invitation', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $user = User::factory()->create();
    $page = Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', 'not-an-email')->call('inviteMember')->assertHasErrors('inviteEmail');

    $page->set('inviteEmail', $user->email)->call('inviteMember')->assertHasNoErrors()->assertSet('emailInviteOpen', true)
        ->assertSet('inviteEmail', '')->assertDontSee('This player wasn’t added or invited')->assertSee('Invitation created. Their email is queued with a link to sign up or sign in and join this group.');

    $this->assertDatabaseHas('group_memberships', ['group_id' => $group->id, 'user_id' => $user->id, 'accepted_at' => null]);
    Notification::assertSentToTimes($user, GroupInvitation::class, 1);
});

test('a directly added friend can leave without removing the friendship', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $friend = User::factory()->create();
    $friendship = Friendship::factory()->accepted()->create(['user_id' => $group->owner_id, 'friend_id' => $friend->id]);
    app(InviteGroupMember::class)->byFriend($group, $group->owner, $friend->id);

    Livewire::actingAs($friend)->test('pages::groups.show', ['group' => $group])->call('leaveGroup')->assertRedirect(route('groups.index'));

    $this->assertDatabaseCount('group_memberships', 0);
    $this->assertModelExists($friendship);
    Notification::assertSentToTimes($friend, GroupMemberAdded::class, 1);
});

test('queued added notifications are skipped after leaving removal or group deletion', function (string $state) {
    $membership = GroupMembership::factory()->accepted()->create();
    $user = $membership->user;
    $notification = unserialize(serialize(new GroupMemberAdded($membership)));
    expect($notification->shouldSend($user, 'mail'))->toBeTrue();
    if ($state === 'deleted-group') {
        $membership->group->delete();
    } elseif ($state === 'pending') {
        $membership->update(['accepted_at' => null]);
    } else {
        $membership->delete();
        if ($state === 'rejoined') {
            GroupMembership::factory()->for($membership->group)->for($user)->accepted()->create();
        }
    }

    expect($notification->shouldSend($user, 'mail'))->toBeFalse();
})->with(['left', 'deleted-group', 'pending', 'rejoined']);

test('added emails link to the group explain membership and escape group content', function () {
    $membership = GroupMembership::factory()->accepted()->for(Group::factory()->state(['name' => '<script>group()</script>']))->create();
    $membership->group->owner->update(['name' => '<script>owner()</script>']);
    $notification = new GroupMemberAdded($membership);
    $message = $notification->toMail($membership->user);
    $html = (string) $message->render();

    expect($notification->via($membership->user))->toBe(['mail']);
    expect($message->actionUrl)->toBe(route('groups.show', $membership->group));
    expect($html)->toContain('no invitation to accept', 'does not reserve a seat', 'leave at any time', '&lt;script&gt;')->not->toContain('<script>');
    expect($notification->shouldSend(User::factory()->create(), 'mail'))->toBeFalse();
});

test('switching invitation methods clears the old warning while preserving the entered email', function () {
    $group = Group::factory()->create();
    $page = Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', 'not-an-email')->call('inviteMember')->assertHasErrors('inviteEmail');

    $page->call('chooseInviteMethod', false)->assertSet('emailInviteOpen', false)->assertHasNoErrors()
        ->assertDontSee('This player wasn’t added or invited')->assertSee('Add selected friend');
    $page->call('chooseInviteMethod', true)->assertSet('emailInviteOpen', true)->assertSet('inviteEmail', 'not-an-email')->assertSee('Email address');
});
