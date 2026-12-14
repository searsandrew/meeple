<?php

use App\Actions\GenerateGroupCode;
use App\Models\GameNight;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\User;
use App\Notifications\GroupMemberAdded;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('new groups receive unique eight character public codes', function () {
    $groups = Group::factory()->count(10)->create();

    expect($groups->pluck('public_code')->unique())->toHaveCount(10);
    foreach ($groups as $group) {
        expect($group->public_code)->toMatch('/^[A-HJ-NP-Z2-9]{8}$/');
    }
});

test('a generated group code collision is regenerated before insertion', function () {
    Group::factory()->create(['public_code' => 'K7MX4R9D']);
    $generator = Mockery::mock(GenerateGroupCode::class);
    $generator->shouldReceive('generate')->twice()->andReturn('K7MX4R9D', 'P8AT6V3X');
    app()->instance(GenerateGroupCode::class, $generator);

    $group = Group::factory()->create();

    expect($group->public_code)->toBe('P8AT6V3X');
});

test('a unique constraint collision on group insertion is retried with a new code', function () {
    Group::factory()->create(['public_code' => 'K7MX4R9D']);

    $group = Group::factory()->create(['public_code' => 'K7MX4R9D']);

    expect($group->public_code)->not->toBe('K7MX4R9D');
    $this->assertDatabaseCount('groups', 2);
});

test('owners and accepted members reach group pages using public codes', function (string $route) {
    $membership = GroupMembership::factory()->accepted()->create();
    $group = $membership->group;
    $path = '/groups/'.$group->public_code.match ($route) {
        'groups.stats' => '/stats',
        'game-nights.create' => '/game-nights/create',
        default => '',
    };

    $this->actingAs($group->owner)->get($path)->assertOk();
    $this->actingAs($membership->user)->get($path)->assertOk();
})->with(['groups.show', 'groups.stats', 'game-nights.create']);

test('numeric group URLs return not found without redirects', function (string $suffix) {
    $group = Group::factory()->create();

    $this->actingAs($group->owner)->get('/groups/'.$group->id.$suffix)->assertNotFound();
})->with(['', '/stats', '/game-nights/create']);

test('public group codes do not grant access to outsiders or pending members', function (string $state, string $suffix) {
    $group = Group::factory()->create();
    $user = User::factory()->create();
    if ($state === 'pending') {
        GroupMembership::factory()->for($group)->for($user)->create();
    }

    $this->actingAs($user)->get('/groups/'.$group->public_code.$suffix)->assertNotFound();
})->with(['outsider', 'pending'])->with(['', '/stats', '/game-nights/create']);

test('renaming a group keeps its code and existing public URL', function () {
    $group = Group::factory()->create();
    $code = $group->public_code;

    Livewire::actingAs($group->owner)->test('pages::groups.show', ['group' => $group])
        ->set('name', 'Renamed group')->call('updateGroup')->assertHasNoErrors();

    $this->assertDatabaseHas('groups', ['id' => $group->id, 'name' => 'Renamed group', 'public_code' => $code]);
    $this->get('/groups/'.$code)->assertOk()->assertSee('Renamed group');
    $group->public_code = 'INVALIDX';
    expect(fn () => $group->save())->toThrow(LogicException::class);
});

test('creating a group redirects to its public code URL', function () {
    $owner = User::factory()->create();

    $page = Livewire::actingAs($owner)->test('pages::groups.index')->set('name', 'New group')->call('createGroup')->assertHasNoErrors();

    $group = Group::query()->sole();
    $page->assertRedirect(url('/groups/'.$group->public_code));
});

test('dashboard group links and planning links use codes from projected queries', function () {
    $group = Group::factory()->create();
    GameNight::factory()->for($group)->create();

    $this->actingAs($group->owner)->get(route('dashboard'))->assertOk()
        ->assertSee(url('/groups/'.$group->public_code), false)
        ->assertSee(url('/groups/'.$group->public_code.'/game-nights/create'), false);
    $this->get(route('game-nights.index'))->assertOk()->assertSee(url('/groups/'.$group->public_code.'/game-nights/create'), false);
});

test('game night breadcrumbs point back to the groups public URL', function () {
    $night = GameNight::factory()->create();

    $this->actingAs($night->host)->get(route('game-nights.show', $night))->assertOk()
        ->assertSee(url('/groups/'.$night->group->public_code), false);
});

test('queued member added emails build their group link using the public code', function () {
    $membership = GroupMembership::factory()->accepted()->create();
    $notification = unserialize(serialize(new GroupMemberAdded($membership)));

    expect($notification->toMail($membership->user)->actionUrl)->toBe(url('/groups/'.$membership->group->public_code));
});

test('the migration backfills existing groups while preserving owners memberships and nights', function () {
    $group = Group::factory()->create();
    Group::factory()->create();
    $membership = GroupMembership::factory()->for($group)->accepted()->create();
    $night = GameNight::factory()->for($group)->create();
    $migration = require database_path('migrations/2026_12_14_163301_add_public_code_to_groups_table.php');
    $migration->down();

    $migration->up();

    $groups = DB::table('groups')->get();
    expect($groups->pluck('public_code')->unique())->toHaveCount(2);
    foreach ($groups as $row) {
        expect($row->public_code)->toMatch('/^[A-HJ-NP-Z2-9]{8}$/');
    }
    $this->assertDatabaseHas('groups', ['id' => $group->id, 'owner_id' => $group->owner_id, 'name' => $group->name]);
    $this->assertDatabaseHas('group_memberships', ['id' => $membership->id, 'group_id' => $group->id]);
    $this->assertDatabaseHas('game_nights', ['id' => $night->id, 'group_id' => $group->id]);
    expect(fn () => DB::table('groups')->where('id', $groups[1]->id)->update(['public_code' => $groups[0]->public_code]))->toThrow(UniqueConstraintViolationException::class);
});
