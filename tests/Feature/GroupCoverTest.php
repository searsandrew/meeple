<?php

use App\Actions\ManageGroupCover;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('owners upload a normalized wide cover that is shown on the group card', function () {
    Storage::fake('local');
    $group = Group::factory()->create();

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('coverUpload', UploadedFile::fake()->image('cover.jpg', 1600, 900))->call('saveGroupCover')->assertHasNoErrors()->assertSet('coverUpload', null);

    $group->refresh();
    Storage::disk('local')->assertExists($group->cover_path);
    $size = getimagesizefromstring(Storage::disk('local')->get($group->cover_path));
    expect([$size[0], $size[1], $size[2]])->toBe([1280, 720, IMAGETYPE_JPEG]);
    $this->get(route('groups.index'))->assertOk()->assertSee($group->coverUrl())->assertSee('data-flux-card-bleed', false)->assertSee('1 member');
    $this->get($group->coverUrl())->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('replacing and removing a cover cleans up the prior image and changes its URL', function () {
    Storage::fake('local');
    $group = Group::factory()->create();
    $covers = app(ManageGroupCover::class);
    $covers->save($group, $group->owner, UploadedFile::fake()->image('first.png', 900, 900));
    $oldPath = $group->fresh()->cover_path;
    $oldUrl = $group->fresh()->coverUrl();

    $covers->save($group, $group->owner, UploadedFile::fake()->image('second.png', 1200, 900));

    $newPath = $group->fresh()->cover_path;
    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($newPath);
    expect($group->fresh()->coverUrl())->not->toBe($oldUrl);
    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->call('removeGroupCover')->assertHasNoErrors();
    expect($group->fresh()->cover_path)->toBeNull();
    Storage::disk('local')->assertMissing($newPath);
});

test('members cannot change a group cover even through a direct Livewire action', function (string $action) {
    Storage::fake('local');
    $group = Group::factory()->create();
    $member = GroupMembership::factory()->for($group)->accepted()->create()->user;

    Livewire::actingAs($member)->test('pages::groups.show', ['group' => $group])->call($action)->assertForbidden();

    expect($group->fresh()->cover_path)->toBeNull();
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with(['saveGroupCover', 'removeGroupCover']);

test('group cover access follows accepted membership and is not publicly exposed', function () {
    Storage::fake('local');
    $group = Group::factory()->create();
    app(ManageGroupCover::class)->save($group, $group->owner, UploadedFile::fake()->image('cover.png'));
    $url = $group->fresh()->coverUrl();
    $member = GroupMembership::factory()->for($group)->accepted()->create();
    $pending = GroupMembership::factory()->for($group)->create();

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($member->user)->get($url)->assertOk();
    $this->actingAs($pending->user)->get($url)->assertNotFound();
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    $member->delete();
    $this->actingAs($member->user)->get($url)->assertNotFound();
});

test('invalid covers leave the existing image unchanged', function (string $case) {
    Storage::fake('local');
    $group = Group::factory()->create(['cover_path' => 'groups/covers/existing.jpg']);
    Storage::disk('local')->put($group->cover_path, 'existing');
    $upload = match ($case) {
        'type' => UploadedFile::fake()->create('image.svg', 1, 'image/svg+xml'),
        'size' => UploadedFile::fake()->image('large.jpg')->size(5121),
        'dimensions' => UploadedFile::fake()->image('wide.png', 4097, 10),
    };

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])->set('coverUpload', $upload)->assertHasErrors('coverUpload');

    expect($group->fresh()->cover_path)->toBe('groups/covers/existing.jpg');
    expect(Storage::disk('local')->allFiles())->toBe(['groups/covers/existing.jpg']);
})->with(['type', 'size', 'dimensions']);

test('group cards count accepted members and the owner without including pending invitations', function () {
    $group = Group::factory()->create(['name' => 'The Saturday Table']);
    GroupMembership::factory()->for($group)->accepted()->create();
    GroupMembership::factory()->for($group)->create();

    $this->actingAs($group->owner)->get(route('groups.index'))->assertOk()->assertSee('2 members')->assertDontSee('3 members')->assertSee(route('groups.show', $group));
});
