<?php

use App\Actions\BoardGameGeek;
use App\Actions\ManageSupportRequests;
use App\Actions\RecoverUserOperations;
use App\Jobs\ImportBggCollection;
use App\Models\AdminAuditLog;
use App\Models\BggCollectionStatus;
use App\Models\Game;
use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Cache::flush();
    Http::preventStrayRequests();
});

test('only verified admins can access support administration', function (): void {
    $this->get(route('admin.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('admin.index'))->assertForbidden();
    $this->actingAs(User::factory()->admin()->unverified()->create())->get(route('admin.index'))->assertRedirect(route('verification.notice'));
    $this->actingAs(User::factory()->admin()->create())->get(route('admin.index'))->assertOk();
});

test('admin ability checks current privileges and verified status', function (): void {
    $admin = User::factory()->admin()->create();
    expect(Gate::forUser($admin)->allows('administer-support'))->toBeTrue();
    $admin->fresh()->forceFill(['is_admin' => false])->save();
    expect(Gate::forUser($admin)->allows('administer-support'))->toBeFalse();
    expect(Gate::forUser(User::factory()->admin()->unverified()->create())->allows('administer-support'))->toBeFalse();
});

test('a mounted admin page stops working after access is revoked', function (): void {
    $admin = User::factory()->admin()->create();
    $request = SupportRequest::factory()->create();
    $component = Livewire::actingAs($admin)->test('pages::admin')->set('statusReason', 'This should be rejected');
    $admin->forceFill(['is_admin' => false])->save();
    $component->call('changeStatus', $request->id, 'resolved')->assertForbidden();
    expect($request->fresh()->status->value)->toBe('new');
    $this->assertDatabaseCount('admin_audit_logs', 0);
});

test('nonadmins cannot bypass the action authorization', function (): void {
    $user = User::factory()->create();
    $request = SupportRequest::factory()->create();
    expect(fn () => app(ManageSupportRequests::class)->changeStatus($user, $request->id, 'resolved', 'Not allowed'))
        ->toThrow(AuthorizationException::class);
    expect($request->fresh()->status->value)->toBe('new');
});

test('admin inbox filters requests and records status changes and reopening', function (): void {
    $admin = User::factory()->admin()->create();
    $request = SupportRequest::factory()->create(['subject' => 'Private import problem']);
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('showInbox', 'new')->assertSee('Private import problem')
        ->set('statusReason', 'Reviewed and corrected import')->call('changeStatus', $request->id, 'resolved')->assertHasNoErrors()->assertDontSee('Private import problem');
    expect($request->fresh()->status->value)->toBe('resolved');
    $this->assertDatabaseHas('admin_audit_logs', ['actor_id' => $admin->id, 'user_id' => $request->user_id, 'support_request_id' => $request->id, 'action' => 'support_status_changed', 'reason' => 'Reviewed and corrected import']);
    $component->set('statusFilter', 'resolved')->assertSee('Private import problem')->set('statusReason', 'User reports the issue persists')->call('changeStatus', $request->id, 'new')->assertHasNoErrors();
    expect($request->fresh()->status->value)->toBe('new');
    expect(AdminAuditLog::query()->latest('id')->firstOrFail()->details)->toBe(['before' => 'resolved', 'after' => 'new']);
});

test('status changes reject missing reasons invalid statuses and missing requests', function (): void {
    $admin = User::factory()->admin()->create();
    $request = SupportRequest::factory()->create();
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('changeStatus', $request->id, 'resolved')->assertHasErrors('reason');
    $component->set('statusReason', 'Invalid status attempt')->call('changeStatus', $request->id, 'deleted')->assertHasErrors('status');
    $component->call('changeStatus', 999999, 'resolved')->assertNotFound();
    expect($request->fresh()->status->value)->toBe('new');
    $this->assertDatabaseCount('admin_audit_logs', 0);
});

test('admins can dismiss requests and repeating the same status creates no duplicate audit', function (): void {
    $admin = User::factory()->admin()->create();
    $request = SupportRequest::factory()->create();
    $component = Livewire::actingAs($admin)->test('pages::admin')->set('statusReason', 'Duplicate of an existing request')
        ->call('changeStatus', $request->id, 'dismissed')->assertHasNoErrors();
    $component->set('statusReason', 'Already dismissed previously')->call('changeStatus', $request->id, 'dismissed')->assertHasNoErrors();
    expect($request->fresh()->status->value)->toBe('dismissed');
    $this->assertDatabaseCount('admin_audit_logs', 1);
});

test('admins can find users by exact email player code or name', function (string $search): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['name' => 'Collection Player', 'email' => 'collection@example.com', 'player_code' => 'K7MX4R9D']);
    Livewire::actingAs($admin)->test('pages::admin')->set('searchTerm', $search)->call('search')->assertHasNoErrors()->assertSee('Collection Player')
        ->call('selectUser', $user->id)->assertSee('Collection import:');
})->with(['collection@example.com', '#K7MX4R9D', 'Collection Pla']);

test('admin user search treats wildcard and SQL input as text', function (): void {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['name' => 'Hidden Player']);
    Livewire::actingAs($admin)->test('pages::admin')->set('searchTerm', "%' OR 1=1 --")->call('search')->assertHasNoErrors()->assertDontSee('Hidden Player');
});

test('reset invalidates old jobs preserves collections and records who acted', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['bgg_username' => 'player', 'bgg_import_token' => 'old-token', 'bgg_collection_status' => 'waiting', 'bgg_collection_requested_at' => now(), 'bgg_collection_synced_at' => now()->subDay()]);
    $game = Game::factory()->create();
    $user->collectionGames()->attach($game);
    $oldJob = new ImportBggCollection($user->id, 'old-token', 'player', now()->addMinutes(15)->getTimestamp());

    Livewire::actingAs($admin)->test('pages::admin')->call('selectUser', $user->id)->set('recoveryReason', 'User requested a stuck import reset')->call('recoverImport', 'reset')->assertHasNoErrors();
    $oldJob->handle(app(BoardGameGeek::class));

    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
    expect($user->fresh()->bgg_import_token)->toBeNull();
    expect($user->fresh()->collectionGames->modelKeys())->toBe([$game->id]);
    $this->assertDatabaseHas('admin_audit_logs', ['actor_id' => $admin->id, 'user_id' => $user->id, 'action' => 'import_reset', 'reason' => 'User requested a stuck import reset']);
    Http::assertNothingSent();
});

test('retry replaces the import token and queues work for the selected user', function (): void {
    config(['services.bgg.token' => 'test-token']);
    Queue::fake([ImportBggCollection::class]);
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['bgg_username' => 'player', 'bgg_import_token' => 'old-token', 'bgg_collection_status' => 'processing', 'bgg_collection_requested_at' => now()]);
    $other = User::factory()->create(['bgg_collection_status' => 'idle']);

    Livewire::actingAs($admin)->test('pages::admin')->call('selectUser', $user->id)->set('recoveryReason', 'Retry after restarting the worker')->call('recoverImport', 'retry')->assertHasNoErrors();

    expect($user->fresh()->bgg_import_token)->not->toBe('old-token')->not->toBeNull();
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Queued);
    expect($other->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::NotImported);
    Queue::assertPushed(ImportBggCollection::class, fn (ImportBggCollection $job): bool => $job->userId === $user->id && $job->token === $user->fresh()->bgg_import_token);
    $this->assertDatabaseHas('admin_audit_logs', ['actor_id' => $admin->id, 'user_id' => $user->id, 'action' => 'import_retry']);
});

test('failed retry rolls back the reset and does not create a success audit', function (): void {
    config(['services.bgg.token' => null]);
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['bgg_username' => 'player', 'bgg_import_token' => 'keep-token', 'bgg_collection_status' => 'waiting']);
    Livewire::actingAs($admin)->test('pages::admin')->call('selectUser', $user->id)->set('recoveryReason', 'Retry unavailable integration')->call('recoverImport', 'retry')->assertHasErrors('collection');
    expect($user->fresh()->bgg_import_token)->toBe('keep-token');
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Waiting);
    $this->assertDatabaseCount('admin_audit_logs', 0);
});

test('recovery requires a reason and refuses unknown operations and completed resets', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['bgg_collection_status' => 'ready']);
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('selectUser', $user->id);
    $component->call('recoverImport', 'reset')->assertHasErrors('reason');
    $component->set('recoveryReason', 'Investigating this account')->call('recoverImport', 'delete')->assertHasErrors('operation');
    $component->call('recoverImport', 'reset')->assertHasErrors('recovery');
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::Ready);
    $this->assertDatabaseCount('admin_audit_logs', 0);
});

test('admin access is managed by explicit command and cannot be mass assigned', function (): void {
    $user = User::factory()->create();
    $user->fill(['is_admin' => true])->save();
    expect($user->fresh()->is_admin)->toBeFalse();
    $this->artisan('support:admin', ['email' => $user->email])->assertSuccessful();
    expect($user->fresh()->is_admin)->toBeTrue();
    $this->artisan('support:admin', ['email' => $user->email, '--revoke' => true])->assertSuccessful();
    expect($user->fresh()->is_admin)->toBeFalse();
    $this->assertDatabaseHas('admin_audit_logs', ['user_id' => $user->id, 'action' => 'admin_granted', 'actor_id' => null]);
    $this->assertDatabaseHas('admin_audit_logs', ['user_id' => $user->id, 'action' => 'admin_revoked', 'actor_id' => null]);
});

test('admin command refuses missing and unverified accounts', function (): void {
    $user = User::factory()->unverified()->create();
    $this->artisan('support:admin', ['email' => 'missing@example.com'])->assertFailed();
    $this->artisan('support:admin', ['email' => $user->email])->assertFailed();
    expect($user->fresh()->is_admin)->toBeFalse();
    $this->assertDatabaseCount('admin_audit_logs', 0);
});

test('nonadmins cannot call recovery operations directly', function (): void {
    $user = User::factory()->create(['bgg_collection_status' => 'waiting', 'bgg_import_token' => 'keep-token']);
    expect(fn () => app(RecoverUserOperations::class)->recoverImport($user, $user->id, 'reset', 'Unauthorized recovery'))
        ->toThrow(AuthorizationException::class);
    expect($user->fresh()->bgg_import_token)->toBe('keep-token');
    $this->assertDatabaseCount('admin_audit_logs', 0);
});

test('retry without a saved BGG username leaves the collection unchanged', function (): void {
    config(['services.bgg.token' => 'test-token']);
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    Queue::fake([ImportBggCollection::class]);
    Livewire::actingAs($admin)->test('pages::admin')->call('selectUser', $user->id)->set('recoveryReason', 'Investigating a missing username')->call('recoverImport', 'retry')->assertHasErrors('bggUsername');
    expect($user->fresh()->bgg_collection_status)->toBe(BggCollectionStatus::NotImported);
    $this->assertDatabaseCount('admin_audit_logs', 0);
    Queue::assertNothingPushed();
});

test('admin inbox escapes request content and keeps audit reasons out of user history', function (): void {
    $admin = User::factory()->admin()->create();
    $request = SupportRequest::factory()->create(['subject' => '<script>subject()</script>', 'message' => '<script>body()</script>']);
    Livewire::actingAs($admin)->test('pages::admin')->call('showInbox', 'new')->assertSee('&lt;script&gt;subject()&lt;/script&gt;', false)
        ->assertSee('&lt;script&gt;body()&lt;/script&gt;', false)->assertDontSee('<script>body()</script>', false)
        ->set('statusReason', 'Internal investigation notes')->call('changeStatus', $request->id, 'resolved')->assertHasNoErrors();
    $this->actingAs($request->user)->get(route('support.index'))->assertOk()->assertSee('Resolved')->assertDontSee('Internal investigation notes');
});

test('registration cannot grant support admin access', function (): void {
    $this->post(route('register'), ['name' => 'New Player', 'email' => 'new-player@example.com',
        'password' => 'password', 'password_confirmation' => 'password', 'is_admin' => true])->assertSessionHasNoErrors();
    expect(User::query()->where('email', 'new-player@example.com')->sole()->is_admin)->toBeFalse();
});

test('selecting requests clears the previous internal note and filtering changes the detail', function (): void {
    $admin = User::factory()->admin()->create();
    $first = SupportRequest::factory()->create(['subject' => 'First open request']);
    $second = SupportRequest::factory()->create(['subject' => 'Second open request']);
    SupportRequest::factory()->create(['subject' => 'A resolved request', 'status' => 'resolved']);
    Livewire::actingAs($admin)->test('pages::admin')->call('selectRequest', $first->id)->set('statusReason', 'A note for the first request')
        ->call('selectRequest', $second->id)->assertSet('statusReason', '')->assertDispatched('support-request-selected')
        ->set('statusFilter', 'resolved')->assertSet('selectedRequestId', null)->assertSee('A resolved request')->assertDontSee('Second open request');
});

test('recovery list highlights failed and stale imports and clear search restores the list', function (): void {
    $this->freezeTime();
    $admin = User::factory()->admin()->create();
    User::factory()->create(['name' => 'Stalled Player', 'bgg_collection_status' => 'waiting', 'bgg_collection_requested_at' => now()->subMinutes(16)]);
    User::factory()->create(['name' => 'Failed Player', 'bgg_collection_status' => 'failed']);
    User::factory()->create(['name' => 'Working Player', 'bgg_collection_status' => 'processing', 'bgg_collection_requested_at' => now()]);
    $component = Livewire::actingAs($admin)->test('pages::admin')->set('workspace', 'users')->assertSee('Stalled Player')->assertSee('Failed Player')->assertDontSee('Working Player');
    $component->set('searchTerm', 'Working Player')->call('search')->assertSee('Working Player')->assertDontSee('Stalled Player');
    $component->call('clearSearch')->assertSet('searchQuery', '')->assertSee('Stalled Player')->assertDontSee('Working Player');
});

test('overview cards open the matching request filter or clear search for imports to check', function (): void {
    $admin = User::factory()->admin()->create();
    SupportRequest::factory()->create(['subject' => 'A completed request', 'status' => 'resolved']);
    $component = Livewire::actingAs($admin)->test('pages::admin')->call('showInbox', 'resolved')->assertSet('workspace', 'inbox')->assertSet('statusFilter', 'resolved')->assertSee('A completed request');
    $component->set('searchTerm', 'Something else')->call('search')->call('showImportsToCheck')->assertSet('workspace', 'users')->assertSet('searchQuery', '')->assertSet('selectedUserId', null);
});
