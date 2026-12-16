<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

test('successful signed in page visits record activity without changing profile modification time', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['updated_at' => now()->subDay()]);
    $other = User::factory()->create();
    $originalUpdatedAt = $user->updated_at->toDateTimeString();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    expect($user->fresh()->last_active_at->toDateTimeString())->toBe(now()->toDateTimeString());
    expect($user->fresh()->updated_at->toDateTimeString())->toBe($originalUpdatedAt);
    expect($other->fresh()->last_active_at)->toBeNull();
});

test('activity writes are throttled to five minutes', function (int $minutes, bool $updates): void {
    $this->freezeTime();
    $lastActive = now()->subMinutes($minutes);
    $user = User::factory()->create(['last_active_at' => $lastActive]);

    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    expect($user->fresh()->last_active_at->toDateTimeString())->toBe(($updates ? now() : $lastActive)->toDateTimeString());
})->with(['inside interval' => [4, false], 'boundary' => [5, true], 'after interval' => [6, true]]);

test('anonymous page visits do not mark any account active', function (): void {
    $user = User::factory()->create();
    $this->get(route('home'))->assertOk();
    expect($user->fresh()->last_active_at)->toBeNull();
});

test('failed forbidden and redirected pages do not count as successful activity', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('admin.index'))->assertForbidden();
    $this->get('/missing-activity-page')->assertNotFound();
    expect($user->fresh()->last_active_at)->toBeNull();

    $unverified = User::factory()->unverified()->create();
    $this->actingAs($unverified)->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    expect($unverified->fresh()->last_active_at)->toBeNull();
});

test('non page requests do not record user activity', function (string $kind): void {
    $user = User::factory()->create();
    Route::middleware('web')->get('/activity-test/json', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->get('/activity-test/image', fn () => response('<svg></svg>', 200, ['Content-Type' => 'image/svg+xml']));
    Route::middleware('web')->post('/activity-test/action', fn () => response('<html>Done</html>'));
    $this->actingAs($user);

    match ($kind) {
        'json' => $this->get('/activity-test/json')->assertOk(),
        'asset' => $this->get('/activity-test/image')->assertOk(),
        'action' => $this->post('/activity-test/action')->assertOk(),
        'head' => $this->head(route('dashboard'))->assertOk(),
    };

    expect($user->fresh()->last_active_at)->toBeNull();
})->with(['json', 'asset', 'action', 'head']);

test('automatic Livewire polling does not keep an idle user active', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['last_active_at' => now()->subDay()]);
    $component = Livewire::actingAs($user)->test('pages::dashboard');
    $baseline = $user->fresh()->last_active_at->toDateTimeString();
    $this->travel(10)->minutes();

    $component->call('refreshOverview')->assertSuccessful();

    expect($user->fresh()->last_active_at->toDateTimeString())->toBe($baseline);
});

test('activity tracking cannot overwrite a newer timestamp from another request', function (): void {
    $this->freezeTime();
    $staleUser = User::factory()->create(['last_active_at' => now()->subHour()]);
    User::query()->whereKey($staleUser->id)->update(['last_active_at' => now()->subMinute()]);

    $this->actingAs($staleUser)->get(route('dashboard'))->assertOk();

    expect($staleUser->fresh()->last_active_at->toDateTimeString())->toBe(now()->subMinute()->toDateTimeString());
});

test('activity is hidden from user serialization and cannot be mass assigned', function (): void {
    $user = User::factory()->create();
    $user->fill(['last_active_at' => now()])->save();
    expect($user->fresh()->last_active_at)->toBeNull();
    User::query()->whereKey($user->id)->update(['last_active_at' => now()]);
    expect($user->fresh()->toArray())->not->toHaveKey('last_active_at');
});
