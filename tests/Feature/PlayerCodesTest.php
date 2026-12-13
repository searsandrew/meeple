<?php

use App\Actions\GeneratePlayerCode;
use App\Models\Friendship;
use App\Models\Group;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('new accounts receive distinct eight character codes without ambiguous characters', function () {
    $users = User::factory()->count(10)->create();

    expect($users->pluck('player_code')->unique())->toHaveCount(10);
    foreach ($users as $user) {
        expect($user->player_code)->toMatch('/^[A-HJ-NP-Z2-9]{8}$/');
    }
});

test('generated code collisions are regenerated before inserting a user', function () {
    User::factory()->create(['player_code' => 'K7MX4R9D']);
    $generator = Mockery::mock(GeneratePlayerCode::class);
    $generator->shouldReceive('generate')->twice()->andReturn('K7MX4R9D', 'P8AT6V3X');
    app()->instance(GeneratePlayerCode::class, $generator);

    $user = User::factory()->create();

    expect($user->player_code)->toBe('P8AT6V3X');
    $this->assertDatabaseHas('users', ['id' => $user->id, 'player_code' => 'P8AT6V3X']);
});

test('an insert rejected by the unique code constraint is retried with a new code', function () {
    User::factory()->create(['player_code' => 'K7MX4R9D']);

    $user = User::factory()->create(['player_code' => 'K7MX4R9D']);

    expect($user->player_code)->not->toBe('K7MX4R9D');
    $this->assertDatabaseCount('users', 2);
});

test('duplicate email failures are not swallowed by code collision retries', function () {
    User::factory()->create(['email' => 'existing@example.test']);

    expect(fn () => User::factory()->create(['email' => 'existing@example.test']))->toThrow(UniqueConstraintViolationException::class);

    $this->assertDatabaseCount('users', 1);
});

test('profile edits preserve the player code and cannot replace it', function () {
    $user = User::factory()->create();
    $code = $user->player_code;

    Livewire::actingAs($user)->test('pages::settings.profile')->set('name', 'Updated Name')->call('updateProfileInformation')->assertHasNoErrors();
    $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Updated Name', 'player_code' => $code]);
    $user->player_code = 'K7MX4R9D';
    expect(fn () => $user->save())->toThrow(LogicException::class);
});

test('exact player codes are searchable regardless of case whitespace or an optional hash', function (string $search) {
    $actor = User::factory()->create();
    $target = User::factory()->create(['name' => 'Unique Target', 'player_code' => 'K7MX4R9D']);
    User::factory()->unverified()->create(['name' => 'Unverified Target', 'player_code' => 'P8AT6V3X']);

    $page = Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', $search)->call('search')->assertHasNoErrors()->assertSee('Unique Target')->assertSee('K7MX4R9D');
    expect($page->instance()->searchResults->getCollection()->modelKeys())->toBe([$target->id]);
    $page->set('searchTerm', 'P8AT6V3X')->call('search')->assertSee('No players found');
})->with(['K7MX4R9D', 'k7mx4r9d', '  k7mx4r9d  ', '#k7mx4r9d']);

test('eight letter names can still be searched when they also look like player codes', function () {
    $actor = User::factory()->create();
    User::factory()->create(['name' => 'Samantha']);

    Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', 'Samantha')->call('search')->assertSee('Samantha');
});

test('numeric identifiers no longer resolve users through player search', function () {
    $actor = User::factory()->create();
    $target = User::factory()->create(['id' => 12345, 'name' => 'Unique Target']);

    $page = Livewire::actingAs($actor)->test('pages::friends')->set('searchTerm', '#'.$target->id)->call('search')->assertSee('No players found')->assertDontSee('Unique Target');
    $page->set('searchTerm', (string) $target->id)->call('search')->assertSee('No players found')->assertDontSee('Unique Target');
});

test('the migration backfills existing users without changing their identities or account details', function () {
    $migration = require database_path('migrations/2026_12_13_013950_add_player_code_to_users_table.php');
    $migration->down();
    DB::table('users')->insert([
        ['id' => 41, 'name' => 'Existing Player', 'email' => 'existing@example.test', 'password' => 'existing-hash'],
        ['id' => 42, 'name' => 'Another Player', 'email' => 'another@example.test', 'password' => 'another-hash'],
    ]);

    $migration->up();

    $users = DB::table('users')->orderBy('id')->get();
    expect($users->pluck('player_code')->unique())->toHaveCount(2);
    foreach ($users as $user) {
        expect($user->player_code)->toMatch('/^[A-HJ-NP-Z2-9]{8}$/');
    }
    $this->assertDatabaseHas('users', ['id' => 41, 'email' => 'existing@example.test', 'password' => 'existing-hash']);
    expect(fn () => DB::table('users')->where('id', 42)->update(['player_code' => $users[0]->player_code]))->toThrow(UniqueConstraintViolationException::class);
});

test('friend requests use player codes and reject numeric account identifiers', function () {
    $actor = User::factory()->create();
    $target = User::factory()->create();

    Livewire::actingAs($actor)->test('pages::friends')->call('sendRequest', (string) $target->id)->assertNotFound();
    $this->assertDatabaseCount('friendships', 0);
    Livewire::test('pages::friends')->call('sendRequest', strtolower($target->player_code))->assertHasNoErrors();
    $this->assertDatabaseHas('friendships', ['user_id' => $actor->id, 'friend_id' => $target->id, 'requested_by' => $actor->id]);
});

test('accepted friends can be filtered by their shared code in the group invitation picker', function () {
    $host = User::factory()->create();
    $friend = User::factory()->create(['name' => 'Chosen Friend']);
    $other = User::factory()->create(['name' => 'Other Friend']);
    foreach ([$friend, $other] as $user) {
        Friendship::factory()->create(['user_id' => $host->id, 'friend_id' => $user->id, 'requested_by' => $host->id, 'accepted_at' => now()]);
    }
    $group = Group::factory()->for($host, 'owner')->create();

    $page = Livewire::actingAs($host)->test('pages::groups.show', ['group' => $group])
        ->set('friendSearch', strtolower($friend->player_code))->assertSee('Chosen Friend')->assertSee($friend->player_code)->assertDontSee('Other Friend');
    expect($page->instance()->availableFriends->modelKeys())->toBe([$friend->id]);
});

test('registration assigns a server generated code instead of accepting a supplied code', function () {
    $this->post(route('register.store'), [
        'name' => 'New Player', 'email' => 'new-player@example.test', 'password' => 'password',
        'password_confirmation' => 'password', 'player_code' => 'K7MX4R9D',
    ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));

    $code = User::query()->where('email', 'new-player@example.test')->sole()->player_code;
    expect($code)->toMatch('/^[A-HJ-NP-Z2-9]{8}$/')->not->toBe('K7MX4R9D');
});
