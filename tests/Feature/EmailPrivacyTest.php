<?php

use App\Models\Friendship;
use App\Models\User;
use Livewire\Livewire;

test('emails are private by default and can be shared only with accepted friends', function (bool $share, string $relationship, bool $verified) {
    $actor = User::factory()->create();
    $other = User::factory()->create(['email' => 'private-player@example.test', 'share_email_with_friends' => $share, 'email_verified_at' => $verified ? now() : null]);
    Friendship::factory()->create([
        'user_id' => $actor->id, 'friend_id' => $other->id, 'requested_by' => $relationship === 'incoming' ? $other->id : $actor->id,
        'accepted_at' => $relationship === 'friends' ? now() : null,
    ]);

    $page = Livewire::actingAs($actor)->test('pages::friends')->set('view', $relationship);

    if ($share && $relationship === 'friends' && $verified) {
        $page->assertSee($other->email)->assertSee('mailto:'.$other->email, false);
    } else {
        $page->assertDontSee($other->email);
    }
})->with([false, true])->with(['friends', 'incoming', 'outgoing'])->with([false, true]);

test('sharing email with friends never exposes it in player search', function () {
    $actor = User::factory()->create();
    $other = User::factory()->create(['share_email_with_friends' => true]);
    Friendship::factory()->accepted()->create(['user_id' => $actor->id, 'friend_id' => $other->id]);

    Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', $other->player_code)->call('search')
        ->set('view', 'incoming')->assertSee($other->name)->assertDontSee($other->email);
});

test('privacy settings update the signed in account and leave another accounts preferences unchanged', function () {
    $actor = User::factory()->create();
    $other = User::factory()->create();
    expect($actor->share_email_with_friends)->toBeFalse();

    $page = Livewire::actingAs($actor)->test('pages::settings.profile')->set('shareEmailWithFriends', true)->call('saveEmailPrivacy')->assertHasNoErrors();

    $this->assertDatabaseHas('users', ['id' => $actor->id, 'share_email_with_friends' => true]);
    $this->assertDatabaseHas('users', ['id' => $other->id, 'share_email_with_friends' => false]);
    $page->set('shareEmailWithFriends', false)->call('saveEmailPrivacy')->assertHasNoErrors();
    $this->assertDatabaseHas('users', ['id' => $actor->id, 'share_email_with_friends' => false]);
});
