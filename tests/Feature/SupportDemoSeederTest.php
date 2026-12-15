<?php

use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\SupportRequest;
use App\Models\User;
use Database\Seeders\SupportDemoSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('demo seeding supplies realistic local scenarios without changing real accounts or queuing work', function (): void {
    $admin = User::factory()->admin()->create();
    $existing = SupportRequest::factory()->create(['subject' => 'A real private request']);
    Notification::fake();
    Queue::fake();

    $this->seed(SupportDemoSeeder::class);
    $this->seed(SupportDemoSeeder::class);

    expect(User::query()->where('email', 'like', '%@support-demo.test')->count())->toBe(4);
    expect(User::query()->where('is_admin', true)->count())->toBe(1);
    expect($admin->fresh()->is_admin)->toBeTrue();
    expect($existing->fresh()->subject)->toBe('A real private request');
    expect(SupportRequest::query()->count())->toBe(6);
    expect(SupportRequest::query()->whereNull('user_id')->count())->toBe(0);
    expect(SupportRequest::query()->where('status', 'resolved')->count())->toBe(1);
    expect(SupportRequest::query()->where('status', 'dismissed')->count())->toBe(1);
    expect(AdminAuditLog::query()->count())->toBe(3);
    expect(Game::query()->where('name_key', 'support demo game')->count())->toBe(4);
    expect(User::query()->where('email', 'maya@support-demo.test')->sole()->bgg_collection_status->value)->toBe('waiting');
    Queue::assertNothingPushed();
    Notification::assertNothingSent();
});

test('demo seeding is refused in production', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    try {
        expect(fn () => app(SupportDemoSeeder::class)->run())->toThrow(LogicException::class, 'Support demo data may only be created locally or in tests.');
        $this->assertDatabaseCount('support_requests', 0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('admin can open a demo request recover its user and resolve it with activity recorded', function (): void {
    $admin = User::factory()->admin()->create();
    $this->seed(SupportDemoSeeder::class);
    $request = SupportRequest::query()->where('subject', '[Demo] My collection has been importing all morning')->sole();

    $component = Livewire::actingAs($admin)->test('pages::admin')->call('selectRequest', $request->id)
        ->assertSee('Could you help me get it unstuck?')->call('selectUser', $request->user_id)->assertSet('workspace', 'users')
        ->set('recoveryReason', 'Cleared the stalled demo import')->call('recoverImport', 'reset')->assertHasNoErrors();
    expect($request->user->fresh()->bgg_collection_status->value)->toBe('ready');
    $component->set('workspace', 'inbox')->call('selectRequest', $request->id)->set('statusReason', 'Demo import reset and saved games checked')
        ->call('changeStatus', $request->id, 'resolved')->assertHasNoErrors()->set('workspace', 'activity')->assertSee('Demo import reset and saved games checked');
    expect($request->fresh()->status->value)->toBe('resolved');
});
