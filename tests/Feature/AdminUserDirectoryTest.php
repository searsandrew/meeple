<?php

use App\Models\User;
use Livewire\Livewire;

test('directory lists paginated users in newest signup order and opens recovery', function (): void {
    $this->freezeTime();
    $admin = User::factory()->admin()->create(['created_at' => now()->subDays(40)]);
    $users = User::factory()->count(21)->create(['created_at' => now()]);
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory')->assertSet('workspace', 'directory');

    expect($component->get('directory')->total())->toBe(22);
    expect($component->get('directory')->getCollection()->modelKeys())->toBe($users->reverse()->take(20)->values()->modelKeys());
    $component->call('setPage', 2, 'directoryPage')->assertSee($users->first()->email)->assertSee($admin->email);
    $component->call('selectUser', $users->first()->id)->assertSet('workspace', 'users')->assertSet('selectedUserId', $users->first()->id)->assertSee('Collection import:');
});

test('directory searches names emails and player codes without a failed import', function (string $search): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Directory Player', 'email' => 'directory-player@example.com', 'player_code' => 'K7MX4R9D']);
    $other = User::factory()->create(['name' => 'Unrelated Person']);

    Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory')->set('directorySearch', $search)->assertHasNoErrors()
        ->assertSee($user->email)->assertDontSee($other->email);
})->with(['Directory Pla', 'directory-player@', '#K7MX4R9D']);

test('directory combines email verification and import filters and resets pagination', function (): void {
    $admin = User::factory()->admin()->create();
    $matched = User::factory()->unverified()->create(['bgg_collection_status' => 'failed']);
    $verified = User::factory()->create(['bgg_collection_status' => 'failed']);
    $ready = User::factory()->unverified()->create(['bgg_collection_status' => 'ready']);
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory')->call('setPage', 2, 'directoryPage')
        ->set('directoryVerification', 'unverified')->assertSet('paginators.directoryPage', 1)
        ->set('directoryImportStatus', 'failed')->assertHasNoErrors()->assertSee($matched->email)->assertDontSee($verified->email)->assertDontSee($ready->email);

    $component->call('clearDirectoryFilters')->assertSet('directoryVerification', 'all')->assertSet('directoryImportStatus', 'all')->assertSee($verified->email)->assertSee($ready->email);
    $component->set('directoryVerification', 'verified')->assertSee($verified->email)->assertDontSee($matched->email);
});

test('directory attention filter includes failed or stale imports but excludes working and completed ones', function (): void {
    $this->freezeTime();
    $admin = User::factory()->admin()->create();
    $failed = User::factory()->create(['bgg_collection_status' => 'failed']);
    $stalled = User::factory()->create(['bgg_collection_status' => 'waiting', 'bgg_collection_requested_at' => now()->subMinutes(15)]);
    $working = User::factory()->create(['bgg_collection_status' => 'processing', 'bgg_collection_requested_at' => now()]);
    $ready = User::factory()->create(['bgg_collection_status' => 'ready']);
    Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory')->set('directoryImportStatus', 'attention')
        ->assertSee($failed->email)->assertSee($stalled->email)->assertDontSee($working->email)->assertDontSee($ready->email);
});

test('directory treats wildcard and SQL input as literal text', function (string $search): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Ordinary Player']);
    Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory')->set('directorySearch', $search)->assertHasNoErrors()->assertSee('No matching users.')->assertDontSee($user->email);
})->with(['%', '_', '#', "' OR 1=1 --"]);

test('directory escapes names and does not render account credentials', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => '<script>attack()</script>', 'bgg_import_token' => 'private-import-token', 'remember_token' => 'private-remember-token']);
    Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory')->assertSee('&lt;script&gt;attack()&lt;/script&gt;', false)
        ->assertDontSee('<script>attack()</script>', false)->assertDontSee('private-import-token')->assertDontSee('private-remember-token')->assertDontSee($user->password, false);
});

test('directory refuses invalid filters and overlong searches', function (): void {
    $admin = User::factory()->admin()->create();
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory');
    $component->set('directoryVerification', 'invalid')->assertHasErrors('directoryVerification')->assertSee('No matching users.');
    $component->set('directoryVerification', 'all')->set('directoryImportStatus', 'invalid')->assertHasErrors('directoryImportStatus')->assertSee('No matching users.');
    $component->set('directoryImportStatus', 'all')->set('directorySearch', str_repeat('a', 101))->assertHasErrors('directorySearch');
});

test('directory search and import filters reset their own paginator', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Specific Member']);
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory')->call('setPage', 2, 'directoryPage')
        ->set('directorySearch', 'Specific Member')->assertSet('paginators.directoryPage', 1)->assertSee($user->email);
    $component->call('setPage', 2, 'directoryPage')->set('directoryImportStatus', 'idle')->assertSet('paginators.directoryPage', 1)->assertSee($user->email);
});

test('nonadmins cannot load directory data or retain access after revocation', function (): void {
    Livewire::actingAs(User::factory()->create())->test('pages::admin')->assertForbidden();
    $admin = User::factory()->admin()->create();
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('showDirectory');
    $admin->forceFill(['is_admin' => false])->save();
    $component->set('directorySearch', 'someone')->assertForbidden();
});
