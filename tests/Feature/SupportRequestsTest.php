<?php

use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function (): void {
    Cache::flush();
});

test('private support requires sign in but is available before email verification', function (): void {
    $this->get(route('support.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())->get(route('support.index'))->assertOk();
});

test('users can send private requests with optional reply information', function (): void {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::support')
        ->set('subject', '  Collection is stuck  ')->set('message', 'My collection has been waiting since yesterday.')
        ->set('replyEmail', 'reply@example.com')->call('submit')->assertHasNoErrors()->assertSet('message', '');

    $this->assertDatabaseHas('support_requests', ['user_id' => $user->id, 'subject' => 'Collection is stuck',
        'message' => 'My collection has been waiting since yesterday.', 'reply_email' => 'reply@example.com', 'status' => 'new', 'diagnostics' => null]);
});

test('reply email and diagnostics are optional', function (): void {
    $user = User::factory()->create();
    Livewire::actingAs($user)->test('pages::support')->set('subject', 'A suggestion')->set('message', 'Please consider a calendar improvement.')->call('submit')->assertHasNoErrors();
    $this->assertDatabaseHas('support_requests', ['user_id' => $user->id, 'reply_email' => null, 'diagnostics' => null]);
});

test('diagnostics are generated from the signed in user only after consent', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['bgg_collection_status' => 'waiting', 'bgg_import_token' => 'secret-token', 'bgg_collection_requested_at' => now()]);

    Livewire::actingAs($user)->test('pages::support')->set('subject', 'Import help')->set('message', 'The collection import has not finished.')
        ->set('includeDiagnostics', true)->call('submit')->assertHasNoErrors();

    expect(SupportRequest::query()->sole()->diagnostics)->toBe(['player_code' => $user->player_code, 'collection_status' => 'waiting', 'collection_requested_at' => now()->toIso8601String()]);
});

test('support validates message subject and optional contact', function (string $field, string $value, string $error): void {
    $user = User::factory()->create();
    Livewire::actingAs($user)->test('pages::support')->set('subject', 'A problem')->set('message', 'Something has gone wrong with my collection.')
        ->set($field, $value)->call('submit')->assertHasErrors($error);
    $this->assertDatabaseCount('support_requests', 0);
})->with([
    'subject required' => ['subject', '   ', 'subject'],
    'subject limit' => ['subject', str_repeat('a', 151), 'subject'],
    'message required' => ['message', '', 'message'],
    'message minimum' => ['message', 'short', 'message'],
    'message limit' => ['message', str_repeat('a', 5001), 'message'],
    'contact email format' => ['replyEmail', 'not-an-email', 'reply_email'],
]);

test('support submissions are limited per account without blocking another account', function (): void {
    $user = User::factory()->create();
    $component = Livewire::actingAs($user)->test('pages::support');
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $component->set('subject', 'A problem')->set('message', 'This is a private support request.')->call('submit')->assertHasNoErrors();
    }
    $component->set('subject', 'Another problem')->set('message', 'This is another private request.')->call('submit')->assertHasErrors('message');
    Livewire::actingAs(User::factory()->create())->test('pages::support')->set('subject', 'Different user')->set('message', 'This request should still be accepted.')->call('submit')->assertHasNoErrors();
    $this->assertDatabaseCount('support_requests', 6);
});

test('history excludes other users and admin reasons and escapes submitted content', function (): void {
    $user = User::factory()->create();
    SupportRequest::factory()->for($user)->create(['subject' => '<script>alert(1)</script>', 'message' => '<img src=x onerror=alert(2)>']);
    SupportRequest::factory()->create(['subject' => 'Other private request', 'message' => 'This must not be visible.']);

    $this->actingAs($user)->get(route('support.index'))->assertOk()
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
        ->assertSee('&lt;img src=x onerror=alert(2)&gt;', false)
        ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<img src=x onerror=alert(2)>', false)
        ->assertDontSee('Other private request')->assertDontSee('This must not be visible.');
});
