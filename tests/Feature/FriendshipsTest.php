<?php

use App\Actions\ManageFriendships;
use App\Models\Friendship;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\User;
use App\Notifications\GroupMemberAdded;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    Cache::flush();
    $this->freezeTime();
});

function friendConnection(User $requester, User $recipient, bool $accepted = false): Friendship
{
    return Friendship::factory()->create(['user_id' => min($requester->id, $recipient->id), 'friend_id' => max($requester->id, $recipient->id), 'requested_by' => $requester->id, 'accepted_at' => $accepted ? now() : null]);
}

test('friends page requires verified sign in', function () {
    $this->get(route('friends.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('friends.index'))->assertRedirect(route('verification.notice'));
});

test('players can find each other accept a request and join a group directly', function () {
    Notification::fake();
    $host = User::factory()->create();
    $friend = User::factory()->create(['name' => 'Taylor Gamer']);
    $group = Group::factory()->for($host, 'owner')->create();

    Livewire::actingAs($host)->test('pages::friends')->set('searchTerm', 'Taylor')->call('search')->assertSee('Taylor Gamer')->call('sendRequest', $friend->player_code)->assertHasNoErrors()->assertSee('Request sent');
    $request = Friendship::query()->sole();
    Livewire::actingAs($friend)->test('pages::friends')->set('view', 'incoming')->assertSee($host->name)->call('accept', $request->id)->assertHasNoErrors();
    expect($host->friends()->get()->modelKeys())->toBe([$friend->id]);
    expect($friend->friends()->get()->modelKeys())->toBe([$host->id]);
    Livewire::actingAs($host)->test('pages::groups.show', ['group' => $group])->set('friendId', (string) $friend->id)->call('addFriend')->assertHasNoErrors()->assertSet('friendId', '');
    $membership = $group->memberships()->sole();
    expect($membership->accepted_at)->not->toBeNull();
    Notification::assertSentToTimes($friend, GroupMemberAdded::class, 1);
    $this->actingAs($friend);
    $this->get(route('groups.show', $group))->assertOk();
});

test('search reveals names and player codes without exposing or searching account email', function () {
    $actor = User::factory()->create();
    $target = User::factory()->create(['name' => 'Taylor Gamer', 'email' => 'private-target@example.com']);
    User::factory()->unverified()->create(['name' => 'Taylor Unverified']);

    $page = Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', 'Taylor')->call('search')->assertSee('Taylor Gamer')->assertSee($target->player_code)
        ->assertDontSee('Taylor Unverified')->assertDontSee('private-target@example.com');
    $page->set('searchTerm', 'private-target@example.com')->call('search')->assertDontSee('Taylor Gamer')->assertSee('No players found');
    $page->set('searchTerm', $target->player_code)->call('search')->assertSee('Taylor Gamer')->assertDontSee('private-target@example.com');
});

test('search does not enumerate players before a query or find the searching player', function () {
    $actor = User::factory()->create(['name' => 'Searchable Person']);
    User::factory()->create(['name' => 'Another Person']);

    $page = Livewire::actingAs($actor)->test('pages::friends')->assertDontSee('Another Person');
    $page->set('searchTerm', $actor->player_code)->call('search')->assertSee('No players found');
});

test('name search treats SQL wildcards as literal characters', function () {
    $actor = User::factory()->create();
    User::factory()->create(['name' => 'Wildcard User']);
    User::factory()->create(['name' => 'Percent %%% Player']);

    Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', '%%%')->call('search')->assertSee('Percent %%% Player')->assertDontSee('Wildcard User');
});

test('search validates minimum names and maximum input length', function (string $search) {
    Livewire::actingAs(User::factory()->create())->test('pages::friends')->set('searchTerm', $search)->call('search')->assertHasErrors('searchTerm');
})->with(['', '  ', 'ab', str_repeat('x', 101)]);

test('search pagination preserves stable player identifiers for duplicate names', function () {
    $actor = User::factory()->create();
    $players = User::factory()->count(16)->create(['name' => 'Same Gamer']);

    $page = Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', 'Same Gamer')->call('search');
    expect($page->instance()->searchResults->getCollection()->modelKeys())->toBe($players->take(15)->modelKeys());
    $page->call('nextPage', 'searchPage');
    expect($page->instance()->searchResults->getCollection()->modelKeys())->toBe([$players->last()->id]);
});

test('requesting oneself an unverified account or a missing account does not create a friendship', function (string $target) {
    $actor = User::factory()->create();
    $code = match ($target) {
        'self' => $actor->player_code,
        'unverified' => User::factory()->unverified()->create()->player_code,
        default => 'NOTFOUND',
    };
    $page = Livewire::actingAs($actor)->test('pages::friends')->call('sendRequest', $code);
    if ($target === 'self') {
        $page->assertHasErrors('friendship')->assertSee('cannot send yourself');
    } else {
        $page->assertNotFound();
    }

    $this->assertDatabaseCount('friendships', 0);
})->with(['self', 'unverified', 'missing']);

test('duplicate requests and crossed requests require explicit acceptance', function (string $state, string $message) {
    $actor = User::factory()->create();
    $other = User::factory()->create();
    $request = $state === 'incoming' ? friendConnection($other, $actor) : friendConnection($actor, $other, $state === 'friends');

    Livewire::actingAs($actor)->test('pages::friends')->call('sendRequest', $other->player_code)->assertHasErrors('friendship')->assertSee($message);

    $this->assertDatabaseCount('friendships', 1);
    expect($request->fresh()->accepted_at !== null)->toBe($state === 'friends');
})->with([
    ['outgoing', 'already pending'], ['incoming', 'already sent you a request'], ['friends', 'already friends'],
]);

test('the higher numbered player can request the lower one and both see the accepted friendship', function () {
    $recipient = User::factory()->create();
    $sender = User::factory()->create();
    app(ManageFriendships::class)->request($sender, $recipient->id);
    $request = Friendship::query()->sole();

    Livewire::actingAs($recipient)->test('pages::friends')->call('accept', $request->id)->assertHasNoErrors();

    expect($request->user_id)->toBe($recipient->id);
    expect($request->requested_by)->toBe($sender->id);
    expect($sender->friends()->pluck('id')->all())->toBe([$recipient->id]);
    expect($recipient->friends()->pluck('id')->all())->toBe([$sender->id]);
});

test('request senders cannot accept or decline and recipients cannot cancel', function (string $operation, string $role) {
    $request = Friendship::factory()->create();
    $actor = $role === 'sender' ? $request->requester : ($request->requested_by === $request->user_id ? $request->secondUser : $request->firstUser);

    Livewire::actingAs($actor)->test('pages::friends')->call($operation, $request->id)->assertNotFound();

    $this->assertModelExists($request);
    expect($request->fresh()->accepted_at)->toBeNull();
})->with([['accept', 'sender'], ['decline', 'sender'], ['cancel', 'recipient'], ['remove', 'recipient']]);

test('unrelated players cannot change another friendship', function (string $operation) {
    $request = Friendship::factory()->create();

    Livewire::actingAs(User::factory()->create())->test('pages::friends')->call($operation, $request->id)->assertNotFound();

    $this->assertModelExists($request);
})->with(['accept', 'decline', 'cancel', 'remove']);

test('accepted friendships cannot be changed through stale request actions', function (string $operation) {
    $request = Friendship::factory()->accepted()->create();
    $actor = $operation === 'cancel' ? $request->requester : ($request->requested_by === $request->user_id ? $request->secondUser : $request->firstUser);

    Livewire::actingAs($actor)->test('pages::friends')->call($operation, $request->id)->assertNotFound();

    $this->assertModelExists($request);
})->with(['accept', 'decline', 'cancel']);

test('senders can cancel and recipients can decline pending requests', function (string $operation) {
    $request = Friendship::factory()->create();
    $actor = $operation === 'cancel' ? $request->requester : ($request->requested_by === $request->user_id ? $request->secondUser : $request->firstUser);

    Livewire::actingAs($actor)->test('pages::friends')->call($operation, $request->id)->assertHasNoErrors();

    $this->assertModelMissing($request);
})->with(['cancel', 'decline']);

test('either friend can remove the connection without changing groups or pending group invites', function (string $role) {
    $group = Group::factory()->create();
    $member = GroupMembership::factory()->for($group)->accepted()->create();
    $request = friendConnection($group->owner, $member->user, true);
    $actor = $role === 'sender' ? $group->owner : $member->user;
    $pending = GroupMembership::factory()->for($member->user)->create();

    Livewire::actingAs($actor)->test('pages::friends')->call('remove', $request->id)->assertHasNoErrors();

    $this->assertModelMissing($request);
    $this->assertModelExists($member);
    $this->assertModelExists($pending);
    expect($group->owner->friends()->count())->toBe(0);
    expect($member->user->friends()->count())->toBe(0);
})->with(['sender', 'recipient']);

test('friend lists show only the signed in players connections', function () {
    $actor = User::factory()->create();
    $friend = User::factory()->create(['name' => 'Accepted Friend']);
    $incoming = User::factory()->create(['name' => 'Incoming Player']);
    $outgoing = User::factory()->create(['name' => 'Outgoing Player']);
    friendConnection($actor, $friend, true);
    friendConnection($incoming, $actor);
    friendConnection($actor, $outgoing);
    Friendship::factory()->create();

    $page = Livewire::actingAs($actor)->test('pages::friends')->assertSee('Accepted Friend')->assertDontSee('Incoming Player')->assertDontSee('Outgoing Player');
    $page->set('view', 'incoming')->assertSee('Incoming Player')->assertDontSee('Accepted Friend')->assertDontSee('Outgoing Player');
    $page->set('view', 'outgoing')->assertSee('Outgoing Player')->assertDontSee('Incoming Player')->assertDontSee('Accepted Friend');
});

test('request and search rate limits prevent further activity', function (string $kind) {
    $actor = User::factory()->create();
    $target = User::factory()->create();
    RateLimiter::increment($kind === 'request' ? 'friend-requests:'.$actor->id : 'friend-search:'.$actor->id, 60, $kind === 'request' ? 10 : 30);
    $page = Livewire::actingAs($actor)->test('pages::friends');
    if ($kind === 'request') {
        $page->call('sendRequest', $target->player_code)->assertHasErrors('friendship')->assertSee('Please wait');
    } else {
        $page->set('searchTerm', 'Player')->call('search')->assertHasErrors('searchTerm')->assertSee('Please wait');
    }

    $this->assertDatabaseCount('friendships', 0);
})->with(['request', 'search']);

test('canceling or declining does not allow repeated requests to the same player within a day', function () {
    $actor = User::factory()->create();
    $target = User::factory()->create();
    $friendships = app(ManageFriendships::class);
    $friendships->request($actor, $target->id);
    $friendships->decline($target, Friendship::query()->sole()->id);

    Livewire::actingAs($actor)->test('pages::friends')->call('sendRequest', $target->player_code)->assertHasErrors('friendship')->assertSee('24 hours');
    $this->travel(24)->hours();
    Livewire::test('pages::friends')->call('sendRequest', $target->player_code)->assertHasNoErrors();

    $this->assertDatabaseCount('friendships', 1);
});

test('deleted players disappear from requests and stale acceptance fails', function () {
    $request = Friendship::factory()->create();
    $recipient = $request->requested_by === $request->user_id ? $request->secondUser : $request->firstUser;
    $page = Livewire::actingAs($recipient)->test('pages::friends')->set('view', 'incoming');
    $request->requester->delete();

    $page->call('accept', $request->id)->assertNotFound();
    $this->assertDatabaseCount('friendships', 0);
});

test('player names are escaped in search and connection lists', function () {
    $actor = User::factory()->create();
    $target = User::factory()->create(['name' => '<script>player()</script>']);
    friendConnection($actor, $target, true);

    Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', $target->player_code)->call('search')
        ->assertSee('&lt;script&gt;player()', false)->assertDontSee('<script>player()</script>', false)->assertDontSee($target->email);
});

test('only accepted verified friends can be invited by player id', function (string $state) {
    Notification::fake();
    $group = Group::factory()->create();
    $target = User::factory()->create();
    if ($state === 'pending') {
        friendConnection($group->owner, $target);
    } elseif ($state === 'unverified') {
        friendConnection($group->owner, $target, true);
        $target->email_verified_at = null;
        $target->save();
    }

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->set('friendId', (string) $target->id)->call('addFriend')->assertHasErrors('friendId');

    $this->assertDatabaseCount('group_memberships', 0);
    Notification::assertNothingSent();
})->with(['stranger', 'pending', 'unverified']);

test('group members cannot invite their friends into someone elses group', function () {
    Notification::fake();
    $member = GroupMembership::factory()->accepted()->create();
    $target = User::factory()->create();
    friendConnection($member->user, $target, true);

    Livewire::actingAs($member->user)->test('pages::groups.show', ['group' => $member->group])->set('friendId', (string) $target->id)->call('addFriend')->assertForbidden();

    $this->assertDatabaseCount('group_memberships', 1);
    Notification::assertNothingSent();
});

test('a removed friend cannot be invited through an already open group form', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $target = User::factory()->create();
    $friendship = friendConnection($group->owner, $target, true);
    $page = Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->set('friendId', (string) $target->id);
    app(ManageFriendships::class)->remove($target, $friendship->id);

    $page->call('addFriend')->assertHasErrors('friendId');

    $this->assertDatabaseCount('group_memberships', 0);
    Notification::assertNothingSent();
});

test('friend picker excludes existing members pending invites and other players friends', function () {
    $group = Group::factory()->create();
    $available = User::factory()->create(['name' => 'Available Friend']);
    $invited = GroupMembership::factory()->for($group)->create();
    $member = GroupMembership::factory()->for($group)->accepted()->create();
    foreach ([$available, $invited->user, $member->user] as $friend) {
        friendConnection($group->owner, $friend, true);
    }
    Friendship::factory()->accepted()->create();

    $page = Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group]);

    expect($page->instance()->availableFriends->modelKeys())->toBe([$available->id]);
    $page->assertDontSee($available->email);
});

test('friend invitations do not duplicate pending or accepted group memberships', function (bool $accepted) {
    Notification::fake();
    $membership = GroupMembership::factory()->create(['accepted_at' => $accepted ? now() : null]);
    friendConnection($membership->group->owner, $membership->user, true);

    Livewire::actingAs($membership->group->owner)->test('pages::groups.show', ['group' => $membership->group])->set('friendId', (string) $membership->user_id)->call('addFriend')->assertHasErrors('friendId');

    $this->assertDatabaseCount('group_memberships', 1);
    Notification::assertNothingSent();
})->with([true, false]);

test('friend and email group invitations share one rate limit', function () {
    Notification::fake();
    $group = Group::factory()->create();
    $target = User::factory()->create();
    friendConnection($group->owner, $target, true);
    RateLimiter::increment('group-invitations:'.$group->owner_id, 60, 10);

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->set('friendId', (string) $target->id)->call('addFriend')->assertHasErrors('friendId')->assertSee('Please wait a minute');

    $this->assertDatabaseCount('group_memberships', 0);
    Notification::assertNothingSent();
});

test('connection cards display player codes instead of numeric ids in every list', function (string $view, bool $actorIsEarlierUser) {
    $earlier = User::factory()->create();
    $later = User::factory()->create();
    $actor = $actorIsEarlierUser ? $earlier : $later;
    $other = $actorIsEarlierUser ? $later : $earlier;
    Friendship::factory()->create([
        'user_id' => $earlier->id, 'friend_id' => $later->id,
        'requested_by' => $view === 'incoming' ? $other->id : $actor->id,
        'accepted_at' => $view === 'friends' ? now() : null,
    ]);

    Livewire::actingAs($actor)->test('pages::friends')->set('view', $view)
        ->assertSee($other->player_code)->assertDontSee('#'.$other->id)->assertDontSee($other->email);
})->with(['friends', 'incoming', 'outgoing'])->with([true, false]);
