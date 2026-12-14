<?php

use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\User;
use App\Notifications\GroupInvitation;
use App\Notifications\GroupSignupInvitation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    RateLimiter::clear('group-invitations:1');
});

test('group pages require registration and email verification', function () {
    $group = Group::factory()->create();

    $this->get(route('groups.index'))->assertRedirect(route('login'));
    $this->get(route('groups.show', $group))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('groups.index'))->assertRedirect(route('verification.notice'));
});

test('users can create a group and become its owner', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::groups.index')
        ->set('name', '  Third Saturday  ')->set('description', 'Monthly games')
        ->call('createGroup')->assertHasNoErrors();

    $this->assertDatabaseHas('groups', ['owner_id' => $user->id, 'name' => 'Third Saturday', 'description' => 'Monthly games']);
    $group = Group::query()->sole();
    $this->get(route('groups.show', $group))->assertOk()->assertSee('Third Saturday')->assertSee('Owner');
});

test('group creation rejects invalid fields without saving', function (string $field, string $value, string $rule) {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::groups.index')->set('name', 'Games')
        ->set($field, $value)->call('createGroup')->assertHasErrors([$field => $rule]);

    $this->assertDatabaseCount('groups', 0);
})->with([
    'blank name' => ['name', '   ', 'required'],
    'long name' => ['name', str_repeat('a', 101), 'max'],
    'long description' => ['description', str_repeat('a', 2001), 'max'],
]);

test('the group list contains only owned and accepted groups', function () {
    $user = User::factory()->create();
    Group::factory()->for($user, 'owner')->create(['name' => 'Owned group']);
    GroupMembership::factory()->for($user)->accepted()->for(Group::factory()->state(['name' => 'Joined group']))->create();
    GroupMembership::factory()->for($user)->for(Group::factory()->state(['name' => 'Invited group']))->create();
    Group::factory()->create(['name' => 'Unrelated secret group']);

    $this->actingAs($user)->get(route('groups.index'))->assertOk()
        ->assertSee('Owned group')->assertSee('Joined group')->assertSee('Invited group')
        ->assertDontSee('Unrelated secret group');
});

test('only owners can manage groups and only members can view them', function (string $role, bool $view, bool $update) {
    $group = Group::factory()->create();
    $user = $role === 'owner' ? $group->owner : User::factory()->create();
    if (in_array($role, ['member', 'invited'])) {
        GroupMembership::factory()->for($group)->for($user)->create(['accepted_at' => $role === 'member' ? now() : null]);
    }

    expect(Gate::forUser($user)->allows('view', $group))->toBe($view);
    expect(Gate::forUser($user)->allows('update', $group))->toBe($update);
})->with([
    'owner' => ['owner', true, true],
    'member' => ['member', true, false],
    'invited' => ['invited', false, false],
    'outsider' => ['outsider', false, false],
]);

test('outsiders and pending invitees cannot open private group details', function (bool $invited) {
    $group = Group::factory()->create();
    $user = User::factory()->create();
    if ($invited) {
        GroupMembership::factory()->for($group)->for($user)->create();
    }

    $this->actingAs($user)->get(route('groups.show', $group))->assertNotFound();
})->with([true, false]);

test('owners can update group details', function () {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('name', 'New name')->set('description', 'New description')->call('updateGroup')->assertHasNoErrors();

    $this->assertDatabaseHas('groups', ['id' => $group->id, 'name' => 'New name', 'description' => 'New description']);
});

test('members cannot perform owner actions', function (string $action) {
    Notification::fake();
    $membership = GroupMembership::factory()->accepted()->create();
    $group = $membership->group;
    $pending = GroupMembership::factory()->for($group)->create();

    Livewire::actingAs($membership->user)->test('pages::groups.show', ['group' => $group])
        ->set('name', 'Stolen group')->set('inviteEmail', $pending->user->email)
        ->call($action, ...($action === 'removeMember' ? [$pending->id] : []))->assertForbidden();

    $this->assertDatabaseHas('groups', ['id' => $group->id, 'name' => $group->name]);
    $this->assertModelExists($pending);
    Notification::assertNothingSent();
})->with(['updateGroup', 'inviteMember', 'removeMember']);

test('owners can invite a registered user with a normalized email', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $friend = User::factory()->create(['email' => 'friend@example.com']);

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', ' FRIEND@EXAMPLE.COM ')->call('inviteMember')->assertHasNoErrors()->assertSet('inviteEmail', '');

    $this->assertDatabaseHas('group_memberships', ['group_id' => $group->id, 'user_id' => $friend->id, 'accepted_at' => null]);
    Notification::assertSentTo($friend, GroupInvitation::class, function (GroupInvitation $notification, array $channels) use ($group): bool {
        return $notification->groupName === $group->name && $channels === ['mail'];
    });
});

test('email invitations support new players and reject invalid emails and the owner', function (string $email, string $message) {
    Notification::fake();
    $owner = User::factory()->create(['email' => 'owner@example.com']);
    $group = Group::factory()->for($owner, 'owner')->create();

    if ($email === 'unknown@example.com') {
        Livewire::actingAs($owner)->test('pages::groups.show', ['group' => $group])
            ->set('inviteEmail', $email)->call('inviteMember')->assertHasNoErrors();
        $this->assertDatabaseHas('group_join_invitations', ['group_id' => $group->id, 'email' => $email]);
        Notification::assertSentOnDemand(GroupSignupInvitation::class);

        return;
    }

    Livewire::actingAs($owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', $email)->call('inviteMember')->assertHasErrors(['inviteEmail'])->assertSee($message);

    $this->assertDatabaseCount('group_memberships', 0);
    Notification::assertNothingSent();
})->with([
    'unknown' => ['unknown@example.com', 'Invitation sent.'],
    'invalid' => ['not-an-email', 'must be a valid email address'],
    'self' => ['owner@example.com', 'You already own this group.'],
    'missing' => ['', 'required'],
]);

test('existing invitations and memberships cannot be invited twice', function (bool $accepted) {
    Notification::fake();
    $membership = GroupMembership::factory()->create(['accepted_at' => $accepted ? now() : null]);

    Livewire::actingAs($membership->group->owner)->test('pages::groups.show', ['group' => $membership->group])
        ->set('inviteEmail', $membership->user->email)->call('inviteMember')->assertHasErrors(['inviteEmail']);

    $this->assertDatabaseCount('group_memberships', 1);
    Notification::assertNothingSent();
})->with([true, false]);

test('invitation sending is rate limited', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $friend = User::factory()->create();
    $key = 'group-invitations:'.$group->owner_id;
    RateLimiter::increment($key, 60, 10);

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('inviteEmail', $friend->email)->call('inviteMember')->assertHasErrors(['inviteEmail'])
        ->assertSee('Please wait a minute');

    $this->assertDatabaseCount('group_memberships', 0);
    Notification::assertNothingSent();
    RateLimiter::clear($key);
});

test('invitees can accept an invitation and view the group', function () {
    $membership = GroupMembership::factory()->create();
    $this->freezeTime();

    Livewire::actingAs($membership->user)->test('pages::groups.index')
        ->call('acceptInvitation', $membership->id)->assertHasNoErrors()->assertRedirect(route('groups.show', $membership->group));

    $this->assertDatabaseHas('group_memberships', ['id' => $membership->id, 'accepted_at' => now()]);
    $this->get(route('groups.show', $membership->group))->assertOk()->assertSee('Leave group');
});

test('invitees can decline an invitation', function () {
    $membership = GroupMembership::factory()->create();

    Livewire::actingAs($membership->user)->test('pages::groups.index')
        ->call('declineInvitation', $membership->id)->assertHasNoErrors();

    $this->assertModelMissing($membership);
});

test('users cannot respond to another persons invitation', function (string $action) {
    $membership = GroupMembership::factory()->create();

    Livewire::actingAs(User::factory()->create())->test('pages::groups.index')
        ->call($action, $membership->id)->assertNotFound();

    $this->assertDatabaseHas('group_memberships', ['id' => $membership->id, 'accepted_at' => null]);
})->with(['acceptInvitation', 'declineInvitation']);

test('accepted memberships cannot be changed through invitation actions', function (string $action) {
    $membership = GroupMembership::factory()->accepted()->create();

    Livewire::actingAs($membership->user)->test('pages::groups.index')
        ->call($action, $membership->id)->assertNotFound();

    $this->assertModelExists($membership);
})->with(['acceptInvitation', 'declineInvitation']);

test('owners can remove members or revoke invitations', function (bool $accepted) {
    $membership = GroupMembership::factory()->create(['accepted_at' => $accepted ? now() : null]);

    Livewire::actingAs($membership->group->owner)->test('pages::groups.show', ['group' => $membership->group])
        ->call('removeMember', $membership->id)->assertHasNoErrors();

    $this->assertModelMissing($membership);
    $this->actingAs($membership->user)->get(route('groups.show', $membership->group))->assertNotFound();
})->with([true, false]);

test('owners cannot remove memberships from another group', function () {
    $group = Group::factory()->create();
    $membership = GroupMembership::factory()->accepted()->create();

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->call('removeMember', $membership->id)->assertNotFound();

    $this->assertModelExists($membership);
});

test('members can leave a group', function () {
    $membership = GroupMembership::factory()->accepted()->create();

    Livewire::actingAs($membership->user)->test('pages::groups.show', ['group' => $membership->group])
        ->call('leaveGroup')->assertRedirect(route('groups.index'));

    $this->assertModelMissing($membership);
});

test('owners cannot leave their group', function () {
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->call('leaveGroup')->assertForbidden();

    $this->assertModelExists($group);
});

test('removed members lose access to an already open group', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $component = Livewire::actingAs($membership->user)->test('pages::groups.show', ['group' => $membership->group]);
    $membership->delete();

    $component->call('$refresh')->assertNotFound();
});

test('queued invitations are skipped after acceptance or revocation', function (string $state) {
    $membership = GroupMembership::factory()->create();
    $notification = unserialize(serialize(new GroupInvitation($membership)));
    if ($state === 'accepted') {
        $membership->update(['accepted_at' => now()]);
    } else {
        $membership->delete();
    }

    expect($notification->shouldSend($membership->user, 'mail'))->toBeFalse();
})->with(['accepted', 'revoked']);

test('group content is escaped on pages and in invitation emails', function () {
    $group = Group::factory()->create(['name' => '<script>group()</script>', 'description' => '<script>description()</script>']);
    $group->owner->update(['name' => '<script>owner()</script>']);
    $membership = GroupMembership::factory()->for($group)->create();

    $this->actingAs($group->owner)->get(route('groups.show', $group))->assertOk()
        ->assertSee($group->name)->assertSee($group->description)->assertSee($group->owner->name)
        ->assertDontSee($group->name, false)->assertDontSee($group->description, false)->assertDontSee($group->owner->name, false);
    $mail = (new GroupInvitation($membership))->toMail($membership->user)->render();

    expect((string) $mail)->toContain('&lt;script&gt;')->not->toContain('<script>');
});
