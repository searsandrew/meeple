<?php

use App\Actions\GameNightAttendance;
use App\Actions\ManageGameNightComments;
use App\Actions\ManageGameNightFood;
use App\Models\GameNight;
use App\Models\GameNightComment;
use App\Models\GameNightFoodItem;
use App\Models\GameNightInvitation;
use App\Models\GameNightSeries;
use App\Models\GroupMembership;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 12:00:00');
    RateLimiter::clear('game-night-comments:1');
    RateLimiter::clear('game-night-food:1');
});

function coordinationGuest(GameNight $night, RsvpStatus $status = RsvpStatus::Going): User
{
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();
    GameNightInvitation::factory()->for($night)->for($member->user)->create(['status' => $status]);

    return $member->user;
}

test('accepted group members may discuss an event before confirming attendance', function () {
    $night = GameNight::factory()->create();
    $member = GroupMembership::factory()->for($night->group)->accepted()->create();

    Livewire::actingAs($member->user)->test('game-night-discussion', ['gameNight' => $night])
        ->set('commentBody', '  Can we try Cascadia?  ')->call('post')->assertHasNoErrors()->assertSet('commentBody', '')->assertSee('Can we try Cascadia?');

    $this->assertDatabaseHas('game_night_comments', ['game_night_id' => $night->id, 'user_id' => $member->user_id, 'body' => 'Can we try Cascadia?']);
});

test('comment authors can edit their own comments and see the edited marker', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $comment = GameNightComment::factory()->for($night)->for($guest, 'author')->create();

    Livewire::actingAs($guest)->test('game-night-discussion', ['gameNight' => $night])
        ->call('edit', $comment->id)->set('editBody', 'New plan')->call('save')->assertHasNoErrors()->assertSee('Edited');

    $this->assertDatabaseHas('game_night_comments', ['id' => $comment->id, 'body' => 'New plan', 'edited_at' => now()]);
});

test('saving an unchanged comment does not mark it edited', function () {
    $night = GameNight::factory()->create();
    $comment = GameNightComment::factory()->for($night)->create();

    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])
        ->call('edit', $comment->id)->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_comments', ['id' => $comment->id, 'edited_at' => null]);
});

test('authors can delete comments and hosts can moderate but cannot rewrite other peoples words', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $ownComment = GameNightComment::factory()->for($night)->for($guest, 'author')->create();
    $moderated = GameNightComment::factory()->for($night)->for($guest, 'author')->create();

    Livewire::actingAs($guest)->test('game-night-discussion', ['gameNight' => $night])->call('remove', $ownComment->id)->assertHasNoErrors();
    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])->call('edit', $moderated->id)->assertForbidden();
    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])->call('remove', $moderated->id)->assertHasNoErrors();

    $this->assertModelMissing($ownComment);
    $this->assertModelMissing($moderated);
});

test('ordinary members cannot edit or delete other peoples comments', function (string $action) {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $comment = GameNightComment::factory()->for($night)->create();

    Livewire::actingAs($guest)->test('game-night-discussion', ['gameNight' => $night])->call($action, $comment->id)->assertForbidden();

    $this->assertModelExists($comment);
})->with(['edit', 'remove']);

test('comments from other event dates cannot be edited or deleted', function (string $action) {
    $night = GameNight::factory()->create();
    $other = GameNight::factory()->for($night->group)->for($night->host, 'host')->create();
    $comment = GameNightComment::factory()->for($other)->create();

    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])->call($action, $comment->id)->assertNotFound();

    $this->assertModelExists($comment);
})->with(['edit', 'remove']);

test('empty or overly long comments fail validation without saving', function (string $body, string $rule) {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])
        ->set('commentBody', $body)->call('post')->assertHasErrors(['commentBody' => $rule]);

    $this->assertDatabaseCount('game_night_comments', 0);
})->with([
    'blank' => ['  ', 'required'],
    'too long' => [str_repeat('a', 4001), 'max'],
]);

test('invalid comment edits leave the original intact', function () {
    $night = GameNight::factory()->create();
    $comment = GameNightComment::factory()->for($night)->create(['body' => 'Original']);

    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])
        ->call('edit', $comment->id)->set('editBody', ' ')->call('save')->assertHasErrors(['editBody']);

    $this->assertDatabaseHas('game_night_comments', ['id' => $comment->id, 'body' => 'Original', 'edited_at' => null]);
});

test('discussion stays available after an event but closes to new comments when canceled', function () {
    $night = GameNight::factory()->create(['starts_at' => now()->subDay(), 'ends_at' => now()->subHours(20)]);
    app(ManageGameNightComments::class)->create($night, $night->host, 'Great game!');
    $night->update(['canceled_at' => now()]);

    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])
        ->assertSee('Great game!')->set('commentBody', 'More plans')->call('post')->assertForbidden();

    $this->assertDatabaseCount('game_night_comments', 1);
});

test('comment authors can still delete their own words on a canceled event', function () {
    $night = GameNight::factory()->canceled()->create();
    $guest = coordinationGuest($night);
    $comment = GameNightComment::factory()->for($night)->for($guest, 'author')->create();

    Livewire::actingAs($guest)->test('game-night-discussion', ['gameNight' => $night])->call('remove', $comment->id)->assertHasNoErrors();

    $this->assertModelMissing($comment);
});

test('comment posting is rate limited', function () {
    $night = GameNight::factory()->create();
    RateLimiter::increment('game-night-comments:'.$night->host_id, 60, 20);

    Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])
        ->set('commentBody', 'Hello')->call('post')->assertHasErrors(['commentBody'])->assertSee('Please wait a minute');

    $this->assertDatabaseCount('game_night_comments', 0);
    RateLimiter::clear('game-night-comments:'.$night->host_id);
});

test('hosts can request a volunteer and confirmed attendees can claim the request', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])
        ->set('foodName', ' Drinks ')->set('foodNotes', 'Enough for six')->call('add')->assertHasNoErrors();
    $item = $night->foodItems()->sole();
    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'name' => 'Drinks', 'claimed_by_id' => null]);

    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])->call('claim', $item->id)->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => $guest->id]);
});

test('attendees can add their own contribution which is automatically claimed by them', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);

    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])
        ->set('foodName', 'Cookies')->set('foodNotes', 'Nut free')->call('add')->assertHasNoErrors()->assertSet('foodName', '');

    $this->assertDatabaseHas('game_night_food_items', ['game_night_id' => $night->id, 'user_id' => $guest->id, 'claimed_by_id' => $guest->id, 'name' => 'Cookies', 'notes' => 'Nut free']);
});

test('only hosts may add unclaimed requests', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);

    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])
        ->set('addMode', 'request')->set('foodName', 'Bring me pizza')->call('add')->assertForbidden();

    $this->assertDatabaseCount('game_night_food_items', 0);
});

test('unconfirmed guests can read food plans but cannot claim or add items', function (RsvpStatus $status) {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night, $status);
    $item = GameNightFoodItem::factory()->for($night)->create(['name' => 'Chips']);

    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])->assertSee('Chips')->call('claim', $item->id)->assertForbidden();
    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])->set('foodName', 'Cookies')->call('add')->assertForbidden();

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => null]);
    $this->assertDatabaseCount('game_night_food_items', 1);
})->with([RsvpStatus::Invited, RsvpStatus::Declined, RsvpStatus::Waitlisted, RsvpStatus::Offered, RsvpStatus::Expired, RsvpStatus::Revoked]);

test('stale claim clicks cannot take an item already claimed by someone else', function () {
    $night = GameNight::factory()->create();
    $first = coordinationGuest($night);
    $second = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->create();
    $food = app(ManageGameNightFood::class);
    $food->claim($night, $first, $item->id);

    Livewire::actingAs($second)->test('game-night-food', ['gameNight' => $night])
        ->call('claim', $item->id)->assertHasErrors(['food'])->assertSee('Someone else has already claimed');

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => $first->id]);
});

test('repeat claim clicks are harmless and the claimant can release an item', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->create();
    $food = app(ManageGameNightFood::class);
    $food->claim($night, $guest, $item->id);
    $food->claim($night, $guest, $item->id);

    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])->call('release', $item->id)->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => null]);
});

test('other attendees cannot release a claim but hosts can', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $other = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'claimant')->create();

    Livewire::actingAs($other)->test('game-night-food', ['gameNight' => $night])->call('release', $item->id)->assertForbidden();
    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])->call('release', $item->id)->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => null]);
});

test('attendees can edit and remove their own contributions', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'author')->for($guest, 'claimant')->create();

    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])
        ->call('edit', $item->id)->set('editName', 'Brownies')->set('editNotes', 'Homemade')->call('save')->assertHasNoErrors();
    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'name' => 'Brownies', 'notes' => 'Homemade', 'claimed_by_id' => $guest->id]);
    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])->call('remove', $item->id)->assertHasNoErrors();

    $this->assertModelMissing($item);
});

test('claiming a host request does not allow rewriting or removing it', function (string $action) {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'claimant')->create();

    Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])->call($action, $item->id)->assertForbidden();

    $this->assertModelExists($item);
})->with(['edit', 'remove']);

test('hosts can edit and remove items created by attendees', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'author')->for($guest, 'claimant')->create();

    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])
        ->call('edit', $item->id)->set('editNotes', 'Enough for everyone')->call('save')->assertHasNoErrors();
    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])->call('remove', $item->id)->assertHasNoErrors();

    $this->assertModelMissing($item);
});

test('invalid food details do not create items', function (string $field, string $value, string $rule) {
    $night = GameNight::factory()->create();

    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])
        ->set('foodName', 'Chips')->set($field, $value)->call('add')->assertHasErrors([$field => $rule]);

    $this->assertDatabaseCount('game_night_food_items', 0);
})->with([
    'blank' => ['foodName', ' ', 'required'],
    'long name' => ['foodName', str_repeat('a', 101), 'max'],
    'long notes' => ['foodNotes', str_repeat('a', 501), 'max'],
]);

test('food actions cannot affect another event date', function (string $action) {
    $night = GameNight::factory()->create();
    $other = GameNight::factory()->for($night->group)->for($night->host, 'host')->create();
    $item = GameNightFoodItem::factory()->for($other)->create();

    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])->call($action, $item->id)->assertNotFound();

    $this->assertModelExists($item);
})->with(['claim', 'release', 'edit', 'remove']);

test('past and canceled events keep food plans read only', function (string $state) {
    $night = GameNight::factory()->create($state === 'canceled'
        ? ['canceled_at' => now()]
        : ['starts_at' => now()->subDay(), 'ends_at' => now()->subHours(20)]);
    $item = GameNightFoodItem::factory()->for($night)->create();

    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])
        ->assertSee('Food plans are read-only')->call('claim', $item->id)->assertForbidden();
    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])->set('foodName', 'More food')->call('add')->assertForbidden();

    $this->assertDatabaseCount('game_night_food_items', 1);
})->with(['past', 'canceled']);

test('dropping out releases food claims for someone else to bring', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'claimant')->create();

    app(GameNightAttendance::class)->respond($night, $guest, 'decline');

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => null]);
});

test('removing a member from the group releases food claims', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'claimant')->create();
    $membership = $night->group->memberships()->where('user_id', $guest->id)->sole();

    Livewire::actingAs($night->host)->test('pages::groups.show', ['group' => $night->group])->call('removeMember', $membership->id)->assertHasNoErrors();

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => null]);
});

test('historical food claims survive attendance cleanup after the event', function () {
    $night = GameNight::factory()->create(['starts_at' => now()->subDay(), 'ends_at' => now()->subHours(20)]);
    $guest = coordinationGuest($night, RsvpStatus::Declined);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'claimant')->create();

    app(GameNightAttendance::class)->reconcile($night);

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => $guest->id]);
});

test('outsiders and pending group members cannot see discussion or food plans', function (bool $pending) {
    $night = GameNight::factory()->create();
    $user = $pending ? GroupMembership::factory()->for($night->group)->create()->user : User::factory()->create();

    Livewire::actingAs($user)->test('game-night-discussion', ['gameNight' => $night])->assertNotFound();
    Livewire::actingAs($user)->test('game-night-food', ['gameNight' => $night])->assertNotFound();
})->with([true, false]);

test('removed members cannot save from previously opened editors', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $comment = GameNightComment::factory()->for($night)->for($guest, 'author')->create(['body' => 'Original']);
    $editor = Livewire::actingAs($guest)->test('game-night-discussion', ['gameNight' => $night])->call('edit', $comment->id)->set('editBody', 'Changed');
    $night->group->memberships()->where('user_id', $guest->id)->delete();

    $editor->call('save')->assertNotFound();

    $this->assertDatabaseHas('game_night_comments', ['id' => $comment->id, 'body' => 'Original']);
});

test('each series occurrence has its own comments and food list', function () {
    $first = GameNight::factory()->for(GameNightSeries::factory(), 'series')->create();
    $second = GameNight::factory()->for($first->group)->for($first->host, 'host')->for($first->series, 'series')->create(['scheduled_date' => '2027-02-20']);
    GameNightComment::factory()->for($first)->create(['body' => 'Only for the first night']);
    GameNightFoodItem::factory()->for($first)->create(['name' => 'First night cake']);

    $this->actingAs($first->host)->get(route('game-nights.show', $second))->assertOk()->assertDontSee('Only for the first night')->assertDontSee('First night cake');
});

test('free text and names are escaped in discussion and food plans', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $guest->update(['name' => '<script>name()</script>']);
    GameNightComment::factory()->for($night)->for($guest, 'author')->create(['body' => '<script>comment()</script>']);
    GameNightFoodItem::factory()->for($night)->for($guest, 'claimant')->create(['name' => '<script>food()</script>', 'notes' => '<script>notes()</script>']);

    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()
        ->assertSee('<script>comment()</script>')->assertSee('<script>food()</script>')->assertSee('<script>notes()</script>')
        ->assertDontSee('<script>name()</script>', false)->assertDontSee('<script>comment()</script>', false)
        ->assertDontSee('<script>food()</script>', false)->assertDontSee('<script>notes()</script>', false);
});

test('invalid food edits leave existing details unchanged', function () {
    $night = GameNight::factory()->create();
    $item = GameNightFoodItem::factory()->for($night)->create(['name' => 'Drinks']);

    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])
        ->call('edit', $item->id)->set('editName', ' ')->call('save')->assertHasErrors(['editName']);

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'name' => 'Drinks']);
});

test('food additions are rate limited', function () {
    $night = GameNight::factory()->create();
    RateLimiter::increment('game-night-food:'.$night->host_id, 60, 20);

    Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])
        ->set('foodName', 'Chips')->call('add')->assertHasErrors(['foodName'])->assertSee('Please wait a minute');

    $this->assertDatabaseCount('game_night_food_items', 0);
    RateLimiter::clear('game-night-food:'.$night->host_id);
});

test('creators cannot alter an item after another attendee takes responsibility for it', function () {
    $night = GameNight::factory()->create();
    $creator = coordinationGuest($night);
    $claimant = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($creator, 'author')->for($claimant, 'claimant')->create();

    Livewire::actingAs($creator)->test('game-night-food', ['gameNight' => $night])->call('edit', $item->id)->assertForbidden();
    Livewire::actingAs($creator)->test('game-night-food', ['gameNight' => $night])->call('remove', $item->id)->assertForbidden();

    $this->assertModelExists($item);
});

test('food editors lose access immediately after removal from the group', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'author')->for($guest, 'claimant')->create(['name' => 'Original']);
    $editor = Livewire::actingAs($guest)->test('game-night-food', ['gameNight' => $night])->call('edit', $item->id)->set('editName', 'Changed');
    $night->group->memberships()->where('user_id', $guest->id)->delete();

    $editor->call('save')->assertNotFound();

    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'name' => 'Original']);
});

test('an event canceled during editing rejects comment and food edits', function () {
    $night = GameNight::factory()->create();
    $comment = GameNightComment::factory()->for($night)->create(['body' => 'Original comment']);
    $item = GameNightFoodItem::factory()->for($night)->create(['name' => 'Original item']);
    $discussion = Livewire::actingAs($night->host)->test('game-night-discussion', ['gameNight' => $night])->call('edit', $comment->id)->set('editBody', 'Changed');
    $food = Livewire::actingAs($night->host)->test('game-night-food', ['gameNight' => $night])->call('edit', $item->id)->set('editName', 'Changed');
    $night->update(['canceled_at' => now()]);

    $discussion->call('save')->assertForbidden();
    $food->call('save')->assertForbidden();

    $this->assertDatabaseHas('game_night_comments', ['id' => $comment->id, 'body' => 'Original comment']);
    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'name' => 'Original item']);
});

test('deleted guest accounts leave readable comments and release food claims', function () {
    $night = GameNight::factory()->create();
    $guest = coordinationGuest($night);
    $comment = GameNightComment::factory()->for($night)->for($guest, 'author')->create(['body' => 'A useful comment']);
    $item = GameNightFoodItem::factory()->for($night)->for($guest, 'author')->for($guest, 'claimant')->create();
    $guest->delete();

    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()->assertSee('Deleted account')->assertSee('A useful comment');

    $this->assertDatabaseHas('game_night_comments', ['id' => $comment->id, 'user_id' => null]);
    $this->assertDatabaseHas('game_night_food_items', ['id' => $item->id, 'claimed_by_id' => null]);
});
