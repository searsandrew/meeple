<?php

use App\Models\GameNight;
use App\Models\Group;
use App\Models\User;
use Livewire\Livewire;

test('overview counts accounts signups groups and future noncanceled game nights', function (): void {
    $this->travelTo('2026-12-16 18:00:00');
    $admin = User::factory()->admin()->create(['created_at' => now()->subDays(40)]);
    User::factory()->create(['created_at' => now()->subDays(2)]);
    User::factory()->create(['created_at' => now()->subDays(7)]);
    User::factory()->create(['created_at' => now()->subDays(7)->subSecond()]);
    User::factory()->create(['created_at' => now()->subDays(30)]);
    User::factory()->unverified()->create(['created_at' => now()->subDays(31)]);
    User::factory()->unverified()->create(['created_at' => now()->addDay()]);
    $groups = Group::factory()->for($admin, 'owner')->count(2)->create();
    $nights = GameNight::factory()->for($groups->first())->for($admin, 'host');
    $nights->create(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(4)]);
    $nights->canceled()->create(['starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHours(4)]);
    $nights->create(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHours(4)]);
    $nights->create(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    $nights->create(['starts_at' => now(), 'ends_at' => now()->addHours(4)]);

    $component = Livewire::actingAs($admin)->test('pages::admin')->assertSet('workspace', 'overview')
        ->assertSee('Community overview')->assertSee('Signups · 7 days')->assertSee('Upcoming game nights');

    expect($component->get('overview'))->toBe(['total_users' => 7, 'verified_users' => 5, 'signups_7_days' => 2, 'signups_30_days' => 4, 'active_24_hours' => 0, 'active_7_days' => 0, 'active_30_days' => 0, 'groups' => 2, 'upcoming_game_nights' => 1]);
});

test('overview supports empty community data and refreshes after a signup', function (): void {
    $this->freezeTime();
    $admin = User::factory()->admin()->create(['created_at' => now()->subDays(40)]);
    $component = Livewire::actingAs($admin)->test('pages::admin');
    expect($component->get('overview'))->toBe(['total_users' => 1, 'verified_users' => 1, 'signups_7_days' => 0, 'signups_30_days' => 0, 'active_24_hours' => 0, 'active_7_days' => 0, 'active_30_days' => 0, 'groups' => 0, 'upcoming_game_nights' => 0]);

    $user = User::factory()->unverified()->create(['name' => 'Newest Community Member']);
    $component->call('refreshOverview')->assertSee('Newest Community Member');
    expect($component->get('overview')['total_users'])->toBe(2);
    expect($component->get('overview')['signups_7_days'])->toBe(1);
    $component->call('showDirectory', 'unverified')->assertSee($user->email)->assertDontSee($admin->email);
});

test('overview recent members are limited and ordered by signup with a stable tie breaker', function (): void {
    $this->freezeTime();
    $admin = User::factory()->admin()->create(['created_at' => now()->subDays(40)]);
    $users = User::factory()->count(6)->create(['created_at' => now()->subHour()]);
    $component = Livewire::actingAs($admin)->test('pages::admin');
    expect($component->get('recentUsers')->modelKeys())->toBe($users->reverse()->take(5)->values()->modelKeys());
});

test('overview counts distinct recently active accounts within rolling boundaries and ignores unknown activity', function (): void {
    $this->travelTo('2026-12-16 18:00:00');
    $admin = User::factory()->admin()->create();
    foreach ([now()->subHour(), now()->subHours(24), now()->subHours(24)->subSecond(), now()->subDays(7), now()->subDays(7)->subSecond(), now()->subDays(30), now()->subDays(30)->subSecond(), now()->addHour(), null] as $lastActive) {
        User::factory()->create(['last_active_at' => $lastActive]);
    }
    $component = Livewire::actingAs($admin)->test('pages::admin')->assertSee('Active · 24 hours')->assertSee('Active · 7 days')->assertSee('Active · 30 days');
    expect($component->get('overview')['active_24_hours'])->toBe(2);
    expect($component->get('overview')['active_7_days'])->toBe(4);
    expect($component->get('overview')['active_30_days'])->toBe(6);
});

test('overview refresh includes subsequent tracked visits', function (): void {
    $this->freezeTime();
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $component = Livewire::actingAs($admin)->test('pages::admin');
    expect($component->get('overview')['active_24_hours'])->toBe(0);
    $this->actingAs($user)->get(route('dashboard'))->assertOk();
    $this->actingAs($admin);
    $component->call('refreshOverview');
    expect($component->get('overview')['active_24_hours'])->toBe(1);
});
