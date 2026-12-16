<?php

use App\Models\AvatarSource;
use App\Models\User;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    config(['avatars.enabled' => true, 'avatars.disk' => 'local', 'avatars.daily_limit' => 25, 'avatars.key' => null]);
});

function detailedAvatarJpeg(): string
{
    $image = imagecreatetruecolor(256, 256);
    for ($y = 0; $y < 256; $y++) {
        for ($x = 0; $x < 256; $x++) {
            imagesetpixel($image, $x, $y, (($x * 13 % 256) << 16) | (($y * 7 % 256) << 8) | (($x + $y) % 256));
        }
    }
    ob_start();
    imagejpeg($image, null, 90);

    return (string) ob_get_clean();
}

test('a remote photo arriving in small chunks retains the pixels at the bottom of the image', function (bool $endsAfterEmptyRead) {
    Storage::fake('local');
    Http::preventStrayRequests();
    $jpeg = detailedAvatarJpeg();
    $body = Utils::streamFor($jpeg);
    $readEmptyChunk = false;
    $stream = FnStream::decorate($body, [
        'read' => function (int $length) use ($body, &$readEmptyChunk): string {
            $chunk = $body->read(min($length, 1024));
            $readEmptyChunk = $chunk === '';

            return $chunk;
        },
        'eof' => function () use ($endsAfterEmptyRead, &$readEmptyChunk, $body): bool {
            return $endsAfterEmptyRead ? $readEmptyChunk : $body->eof();
        },
    ]);
    Http::fake(['https://unavatar.io/x/example?fallback=false' => Http::response($stream, 200, ['Content-Type' => 'image/jpeg'])]);
    $user = User::factory()->create(['avatar_source' => AvatarSource::X, 'avatar_identifier' => 'example']);

    $response = $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

    $expected = imagecreatefromstring($jpeg);
    $actual = imagecreatefromstring($response->getContent());
    expect(imagecolorat($actual, 128, 240))->toBe(imagecolorat($expected, 128, 240));
    $this->get($user->avatarUrl())->assertOk();
    Http::assertSentCount(1);
})->with(['ends with final data chunk' => false, 'ends with empty read' => true]);

test('an incomplete jpeg is rejected instead of being saved with gray missing pixels', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['https://unavatar.io/x/example?fallback=false' => Http::response(substr(detailedAvatarJpeg(), 0, 2048), 200, ['Content-Type' => 'image/jpeg'])]);
    $user = User::factory()->create(['avatar_source' => AvatarSource::X, 'avatar_identifier' => 'example']);

    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

    expect(Storage::disk('local')->allFiles('avatars/remote'))->toBe([]);
    Http::assertSentCount(1);
});

test('photos cached by the old partial reader are fetched again and then cached normally', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $oldPath = 'avatars/remote/partial.png';
    Storage::disk('local')->put($oldPath, 'old partially decoded photo');
    Cache::put('avatar-v1:'.hash_hmac('sha256', 'x:example', (string) config('app.key')), ['status' => 'ready', 'path' => $oldPath], 604800);
    Http::fake(['https://unavatar.io/x/example?fallback=false' => Http::response(detailedAvatarJpeg(), 200)]);
    $user = User::factory()->create(['avatar_source' => AvatarSource::X, 'avatar_identifier' => 'example']);

    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get($user->avatarUrl())->assertOk();

    Http::assertSentCount(1);
});

test('interrupted image streams fall back to initials without caching a partial photo', function (string $failure) {
    Storage::fake('local');
    Http::preventStrayRequests();
    $body = Utils::streamFor(detailedAvatarJpeg());
    $stream = FnStream::decorate($body, ['read' => function (int $length) use ($body, $failure): string {
        if ($body->tell() >= 1024) {
            if ($failure === 'exception') {
                throw new RuntimeException('Read timed out.');
            }

            return '';
        }

        return $body->read(min($length, 1024));
    }]);
    Http::fake(['https://unavatar.io/x/example?fallback=false' => Http::response($stream, 200)]);
    $user = User::factory()->create(['avatar_source' => AvatarSource::X, 'avatar_identifier' => 'example']);

    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    $this->get($user->avatarUrl())->assertOk();

    expect(Storage::disk('local')->allFiles('avatars/remote'))->toBe([]);
    Http::assertSentCount(1);
})->with(['exception', 'stalled']);

test('oversized downloads stop at the size limit and are never stored', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $body = Utils::streamFor(detailedAvatarJpeg().str_repeat('x', 3 * 1024 * 1024));
    $bytesRead = 0;
    $stream = FnStream::decorate($body, ['read' => function (int $length) use ($body, &$bytesRead): string {
        $chunk = $body->read($length);
        $bytesRead += strlen($chunk);

        return $chunk;
    }]);
    Http::fake(['https://unavatar.io/x/example?fallback=false' => Http::response($stream, 200)]);
    $user = User::factory()->create(['avatar_source' => AvatarSource::X, 'avatar_identifier' => 'example']);

    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

    expect($bytesRead)->toBe(2 * 1024 * 1024 + 1);
    expect(Storage::disk('local')->allFiles('avatars/remote'))->toBe([]);
    Http::assertSentCount(1);
});

test('uploading an incomplete jpeg keeps the saved photo and shows a processing error', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $user = User::factory()->create(['avatar_source' => AvatarSource::Initials]);
    $file = UploadedFile::fake()->createWithContent('incomplete.jpg', substr(detailedAvatarJpeg(), 0, 2048));

    Livewire::actingAs($user)->test('pages::settings.profile')->set('avatarSource', 'upload')->set('avatarUpload', $file)
        ->call('saveAvatar')->assertHasErrors('avatarUpload')->assertSee('This photo could not be processed.');

    expect($user->fresh()->avatar_source)->toBe(AvatarSource::Initials);
    expect(Storage::disk('local')->allFiles('avatars/uploads'))->toBe([]);
    Http::assertNothingSent();
});

test('automatic photos are fetched once cached privately and served through a local player code URL', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $image = UploadedFile::fake()->image('avatar.png', 128, 128)->get();
    Http::fake(['https://unavatar.io/email/*' => Http::response($image, 200, ['Content-Type' => 'image/png'])]);
    $user = User::factory()->create(['email' => 'avatar@example.test']);
    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

    $this->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->url() === 'https://unavatar.io/email/avatar%40example.test?fallback=false');
    expect($user->avatarUrl())->toContain('/players/'.$user->player_code.'/avatar')->not->toContain($user->email, 'unavatar.io');
    expect(Storage::disk('local')->allFiles('avatars/remote'))->toHaveCount(1);
});

test('source preferences accept profile links preview without saving then persist the selected source', function (string $source, string $input, string $identifier) {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['https://unavatar.io/'.$source.'/*' => Http::response(UploadedFile::fake()->image('avatar.png')->get(), 200)]);
    $user = User::factory()->create();
    $page = Livewire::actingAs($user)->test('pages::settings.profile')->set('avatarSource', $source)->set('avatarIdentifier', $input)
        ->call('previewAvatar')->assertHasNoErrors()->assertSee('Photo found. Save to use it.');
    expect($user->fresh()->avatar_source)->toBe(AvatarSource::Auto);
    $previewUrl = $page->get('avatarPreviewUrl');
    $this->get($previewUrl)->assertOk()->assertHeader('Content-Type', 'image/png');

    $page->call('saveAvatar')->assertHasNoErrors();

    expect($user->fresh()->avatar_source->value)->toBe($source);
    expect($user->fresh()->avatar_identifier)->toBe($identifier);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://unavatar.io/'.$source.'/'.rawurlencode($identifier).'?'));
})->with([
    ['facebook', 'https://www.facebook.com/profile.php?id=123456789', '123456789'],
    ['facebook', 'https://www.facebook.com/people/Example/123456789', '123456789'],
    ['facebook', 'facebook.com/Example.Name', 'example.name'],
    ['x', 'https://twitter.com/ExampleName', 'examplename'],
    ['github', '@example-user', 'example-user'],
    ['instagram', 'https://www.instagram.com/example.name/', 'example.name'],
]);

test('invalid sources and mismatched or unsafe profile links are rejected without network requests', function (string $source, string $identifier, string $field) {
    Http::fake();
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.profile')->set('avatarSource', $source)->set('avatarIdentifier', $identifier)->call('previewAvatar')->assertHasErrors($field);

    expect($user->fresh()->avatar_source)->toBe(AvatarSource::Auto);
    Http::assertNothingSent();
})->with([
    ['unknown', 'example', 'avatarSource'],
    ['facebook', 'https://x.com/example', 'avatarIdentifier'],
    ['x', 'http://127.0.0.1/avatar', 'avatarIdentifier'],
    ['github', 'https://github.com.evil.test/example', 'avatarIdentifier'],
    ['facebook', 'javascript:alert(1)', 'avatarIdentifier'],
    ['x', '', 'avatarIdentifier'],
]);

test('an uploaded photo is processed stored privately and visible after saving', function () {
    Storage::fake('local');
    Http::fake();
    $user = User::factory()->create();
    $file = UploadedFile::fake()->image('my-photo.jpg', 640, 480);

    Livewire::actingAs($user)->test('pages::settings.profile')->set('avatarSource', 'upload')->set('avatarUpload', $file)
        ->call('previewAvatar')->assertHasNoErrors()->call('saveAvatar')->assertHasNoErrors();

    $user->refresh();
    expect($user->avatar_source)->toBe(AvatarSource::Upload);
    Storage::disk('local')->assertExists($user->avatar_upload_path);
    $bytes = Storage::disk('local')->get($user->avatar_upload_path);
    $size = getimagesizefromstring($bytes);
    expect([$size[0], $size[1], $size[2]])->toBe([256, 256, IMAGETYPE_PNG]);
    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/png');
    Http::assertNothingSent();
});

test('invalid oversized and overly large dimension uploads leave the current photo unchanged', function (string $fileType) {
    Storage::fake('local');
    $user = User::factory()->create(['avatar_source' => AvatarSource::Initials]);
    $file = match ($fileType) {
        'svg' => UploadedFile::fake()->createWithContent('avatar.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
        'size' => UploadedFile::fake()->image('large.png')->size(3000),
        'dimensions' => UploadedFile::fake()->image('wide.png', 2049, 10),
        default => UploadedFile::fake()->createWithContent('fake.png', '<html>not an image</html>'),
    };

    Livewire::actingAs($user)->test('pages::settings.profile')->set('avatarSource', 'upload')->set('avatarUpload', $file)->call('saveAvatar')->assertHasErrors('avatarUpload');

    expect($user->fresh()->avatar_source)->toBe(AvatarSource::Initials);
    expect(Storage::disk('local')->allFiles('avatars/uploads'))->toBe([]);
})->with(['svg', 'size', 'dimensions', 'invalid']);

test('choosing initials deletes the old uploaded photo and performs no external lookup', function () {
    Storage::fake('local');
    Http::fake();
    Storage::disk('local')->put('avatars/uploads/old.png', UploadedFile::fake()->image('old.png')->get());
    $user = User::factory()->create(['avatar_source' => AvatarSource::Upload, 'avatar_upload_path' => 'avatars/uploads/old.png']);

    Livewire::actingAs($user)->test('pages::settings.profile')->set('avatarSource', 'initials')->call('saveAvatar')->assertHasNoErrors();

    Storage::disk('local')->assertMissing('avatars/uploads/old.png');
    expect($user->fresh()->avatar_upload_path)->toBeNull();
    $this->get($user->fresh()->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    Http::assertNothingSent();
});

test('a missing remote photo is cached and falls back to initials', function () {
    Storage::fake('local');
    Http::fake(['https://unavatar.io/*' => Http::response('', 404)]);
    $user = User::factory()->create(['name' => 'Missing Photo']);

    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertSee('MP')->assertHeader('Content-Type', 'image/svg+xml');
    $this->get($user->avatarUrl())->assertOk();

    Http::assertSentCount(1);
    Livewire::test('pages::settings.profile')->call('previewAvatar')->assertHasNoErrors()->assertSee('No photo found.');
    Http::assertSentCount(1);
});

test('rate limits stop further lookups across users and show a useful preview message', function () {
    Http::fake(['https://unavatar.io/*' => Http::response('', 429, ['Retry-After' => '120'])]);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($user)->get($user->avatarUrl())->assertOk();

    $this->get($other->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    Livewire::test('pages::settings.profile')->set('avatarSource', 'x')->set('avatarIdentifier', 'example')->call('previewAvatar')
        ->assertHasNoErrors()->assertSee('temporarily unavailable');

    Http::assertSentCount(1);
    expect(Cache::has('unavatar:cooldown'))->toBeTrue();
});

test('a failed source check does not replace the saved profile photo', function () {
    Http::fake(['https://unavatar.io/*' => Http::failedConnection()]);
    $user = User::factory()->create(['avatar_source' => AvatarSource::Initials]);

    Livewire::actingAs($user)->test('pages::settings.profile')->set('avatarSource', 'x')->set('avatarIdentifier', 'example')->call('saveAvatar')->assertHasErrors('avatarSource');

    expect($user->fresh()->avatar_source)->toBe(AvatarSource::Initials);
    Http::assertSentCount(1);
});

test('invalid image responses and redirects never become profile images', function (int $status, string $body) {
    Storage::fake('local');
    Http::fake(['https://unavatar.io/*' => Http::response($body, $status, ['Location' => 'http://127.0.0.1/private'])]);
    $user = User::factory()->create();

    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

    expect(Storage::disk('local')->allFiles('avatars/remote'))->toBe([]);
    Http::assertSentCount(1);
})->with([[302, ''], [200, '<html>not a photo</html>']]);

test('the daily request budget prevents extra upstream requests', function () {
    Http::fake();
    RateLimiter::increment('unavatar:daily', 86400, 25);
    $user = User::factory()->create();

    $this->actingAs($user)->get($user->avatarUrl())->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

    Http::assertNothingSent();
});

test('avatars require sign in and use player codes instead of primary keys', function () {
    $user = User::factory()->create(['avatar_source' => AvatarSource::Initials]);

    $this->get($user->avatarUrl())->assertRedirect(route('login'));
    $this->actingAs($user)->get('/players/'.$user->id.'/avatar')->assertNotFound();
    $this->get($user->avatarUrl())->assertOk();
});

test('preview images belong to the viewer and cannot expose another users preview', function () {
    Storage::fake('local');
    Http::fake(['https://unavatar.io/*' => Http::response(UploadedFile::fake()->image('avatar.png')->get(), 200)]);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $page = Livewire::actingAs($user)->test('pages::settings.profile')->call('previewAvatar')->assertHasNoErrors();
    $url = $page->get('avatarPreviewUrl');
    $this->get($url)->assertHeader('Content-Type', 'image/png');

    $this->actingAs($other)->get($url)->assertHeader('Content-Type', 'image/svg+xml');

    Http::assertSentCount(1);
});
