<?php

use App\Models\Friendship;
use App\Models\GameNight;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

function dashboardNight(User $viewer, array $attributes = [], bool $hosting = false): GameNight
{
    $group = $hosting ? Group::factory()->for($viewer, 'owner')->create() : Group::factory()->create();
    if (! $hosting) {
        GroupMembership::factory()->for($group)->for($viewer)->accepted()->create();
    }

    return GameNight::factory()->for($group)->create(array_replace(['starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHours(4)], $attributes));
}

test('dashboard requires email verification', function () {
    $this->actingAs(User::factory()->unverified()->create())->get(route('dashboard'))->assertRedirect(route('verification.notice'));
});

test('new players see an actionable welcome without placeholder panels', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()->assertSee('Make room for game night.')
        ->assertSee('Create your first group')->assertSee('Explore game nights')->assertSee('caught up on game-night invitations')->assertDontSee('placeholder-pattern');
});

test('next night chooses confirmed participation or hosting rather than an unanswered invitation', function () {
    $this->freezeTime();
    $viewer = User::factory()->create();
    $invited = dashboardNight($viewer, ['starts_at' => now()->addHour()]);
    $invited->invitations()->create(['user_id' => $viewer->id, 'status' => RsvpStatus::Invited]);
    $confirmed = dashboardNight($viewer);
    $confirmed->invitations()->create(['user_id' => $viewer->id, 'status' => RsvpStatus::Going]);
    dashboardNight($viewer, ['starts_at' => now()->addDays(3)], true);

    $page = Livewire::actingAs($viewer)->test('pages::dashboard');

    expect($page->instance()->overview['next']->id)->toBe($confirmed->id);
    expect($page->instance()->overview['invitations']->modelKeys())->toBe([$invited->id]);
    expect($page->instance()->overview['upcoming']->modelKeys())->not->toContain($confirmed->id);
});

test('an in progress hosted night remains next while ended and canceled nights are excluded', function () {
    $this->freezeTime();
    $viewer = User::factory()->create();
    $active = dashboardNight($viewer, ['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()], true);
    dashboardNight($viewer, ['title' => 'Ended private plan', 'starts_at' => now()->subHours(3), 'ends_at' => now()->subHour()], true);
    dashboardNight($viewer, ['title' => 'Canceled private plan', 'canceled_at' => now()], true);

    $page = Livewire::actingAs($viewer)->test('pages::dashboard')->assertSee('Happening now')->assertDontSee('Ended private plan')->assertDontSee('Canceled private plan');

    expect($page->instance()->overview['next']->id)->toBe($active->id);
});

test('needs a reply includes invited and active seat offers but excludes other statuses and expired offers', function () {
    $this->freezeTime();
    $viewer = User::factory()->create();
    $expected = [];
    foreach (RsvpStatus::cases() as $status) {
        $night = dashboardNight($viewer);
        $night->invitations()->create(['user_id' => $viewer->id, 'status' => $status, 'offer_expires_at' => $status === RsvpStatus::Offered ? now()->addHour() : null]);
        if (in_array($status, [RsvpStatus::Invited, RsvpStatus::Offered], true)) {
            $expected[] = $night->id;
        }
    }
    $expired = dashboardNight($viewer);
    $expired->invitations()->create(['user_id' => $viewer->id, 'status' => RsvpStatus::Offered, 'offer_expires_at' => now()->subSecond()]);

    $page = Livewire::actingAs($viewer)->test('pages::dashboard')->assertSee('Seat held for you')->assertSee('Reply by');

    expect($page->instance()->overview['invitations']->modelKeys())->toBe($expected);
    expect($page->instance()->overview['invitationCount'])->toBe(2);
});

test('dashboard cannot expose another groups nights even through stale event invitations', function () {
    $viewer = User::factory()->create();
    $night = GameNight::factory()->create(['title' => 'Secret night title']);
    $night->invitations()->create(['user_id' => $viewer->id, 'status' => RsvpStatus::Invited]);
    $pending = GroupMembership::factory()->for($viewer)->create();
    GameNight::factory()->for($pending->group)->create(['title' => 'Pending membership night']);

    Livewire::actingAs($viewer)->test('pages::dashboard')->assertDontSee('Secret night title')->assertDontSee('Pending membership night');
});

test('dashboard shows only personal group invitations and incoming friend requests', function () {
    $viewer = User::factory()->create();
    $pending = GroupMembership::factory()->for($viewer)->create();
    GroupMembership::factory()->create();
    $sender = User::factory()->create();
    Friendship::factory()->create(['user_id' => min($viewer->id, $sender->id), 'friend_id' => max($viewer->id, $sender->id), 'requested_by' => $sender->id]);
    Friendship::factory()->create();

    $page = Livewire::actingAs($viewer)->test('pages::dashboard')->assertSee($pending->group->name)->assertSee('1 friend request');

    expect($page->instance()->overview['groupInvitationCount'])->toBe(1);
    expect($page->instance()->overview['friendRequestCount'])->toBe(1);
    expect($page->instance()->overview['groups'])->toBeEmpty();
});

test('dashboard limits cards while preserving the total invitation count', function () {
    $this->freezeTime();
    $viewer = User::factory()->create();
    for ($number = 0; $number < 8; $number++) {
        $night = dashboardNight($viewer);
        $night->invitations()->create(['user_id' => $viewer->id, 'status' => RsvpStatus::Invited]);
    }

    $page = Livewire::actingAs($viewer)->test('pages::dashboard');

    expect($page->instance()->overview['upcoming'])->toHaveCount(6);
    expect($page->instance()->overview['invitations'])->toHaveCount(4);
    expect($page->instance()->overview['invitationCount'])->toBe(8);
});

test('dashboard refresh reflects RSVPs and membership loss', function () {
    $viewer = User::factory()->create();
    $night = dashboardNight($viewer);
    $invitation = $night->invitations()->create(['user_id' => $viewer->id, 'status' => RsvpStatus::Invited]);
    $page = Livewire::actingAs($viewer)->test('pages::dashboard');
    expect($page->instance()->overview['next'])->toBeNull();
    $invitation->update(['status' => RsvpStatus::Going]);

    $page->call('refreshOverview');
    expect($page->instance()->overview['next']->id)->toBe($night->id);
    $night->group->memberships()->where('user_id', $viewer->id)->delete();
    $page->call('refreshOverview');
    expect($page->instance()->overview['next'])->toBeNull();
    expect($page->instance()->overview['upcoming'])->toBeEmpty();
});

test('dashboard escapes player supplied event group and location text', function () {
    $viewer = User::factory()->create();
    $night = dashboardNight($viewer, ['title' => '<script>night()</script>', 'location' => '<script>location()</script>'], true);
    $night->group->update(['name' => '<script>group()</script>']);

    $this->actingAs($viewer)->get(route('dashboard'))->assertOk()->assertSee('&lt;script&gt;night()', false)->assertDontSee('<script>night()</script>', false)
        ->assertDontSee('<script>location()</script>', false)->assertDontSee('<script>group()</script>', false);
});
