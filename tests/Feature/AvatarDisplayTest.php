<?php

use App\Actions\BrowseGameNights;
use App\Models\GameNight;
use App\Models\User;
use Livewire\Livewire;

test('admin user lists render profile photo URLs rather than initials alone', function () {
    $admin = User::factory()->admin()->create();
    $player = User::factory()->create(['avatar_revision' => 7]);

    Livewire::actingAs($admin)->test('pages::admin')->assertSee($player->avatarUrl());
    Livewire::test('pages::admin')->set('workspace', 'directory')->assertSee($player->avatarUrl());
});

test('game discovery loads the fields needed to display a hosts current profile photo', function () {
    $host = User::factory()->create(['avatar_revision' => 4]);
    $night = GameNight::factory()->for($host, 'host')->create();

    $found = app(BrowseGameNights::class)->query($night->group->owner, '')->findOrFail($night->id);

    expect($found->host->avatarUrl())->toBe($host->avatarUrl());
});
