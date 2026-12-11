<?php

use App\Actions\BoardGameGeek;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['services.bgg.token' => 'test-token']);
    Cache::flush();
    Http::preventStrayRequests();
});

afterEach(function () {
    Sleep::fake(false);
});

function bggSearchXml(): string
{
    return '<items><item type="boardgame" id="295947"><name value="Cascadia"/><yearpublished value="2021"/></item><item type="boardgameexpansion" id="400001"><name value="Cascadia: Expansion"/><yearpublished value="0"/></item></items>';
}

function bggGameXml(string $thumbnail = 'https://cf.geekdo-images.com/cover.jpg'): string
{
    return '<items><item type="boardgame" id="295947"><name type="alternate" value="Alternate"/><name type="primary" value="Cascadia"/><yearpublished value="2021"/><thumbnail>'.htmlspecialchars($thumbnail).'</thumbnail><minplayers value="1"/><maxplayers value="4"/><playingtime value="45"/></item></items>';
}

test('search uses authenticated XML requests and caches matching games', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response(bggSearchXml())]);
    $bgg = app(BoardGameGeek::class);

    expect($bgg->search(' Cascadia '))->toBe([
        ['id' => 295947, 'name' => 'Cascadia', 'year' => 2021],
        ['id' => 400001, 'name' => 'Cascadia: Expansion', 'year' => null],
    ]);
    $bgg->search('cascadia');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-token')
        && $request['query'] === 'Cascadia' && $request['type'] === 'boardgame,boardgameexpansion');
});

test('search skips invalid items and limits results to twenty', function () {
    $items = '<item type="videogame" id="1"><name value="Not a board game"/></item><item type="boardgame" id="0"><name value="Invalid"/></item><item type="boardgame" id="2"><name value=""/></item>';
    for ($id = 3; $id <= 24; $id++) {
        $items .= '<item type="boardgame" id="'.$id.'"><name value="Game '.$id.'"/></item>';
    }
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('<items>'.$items.'</items>')]);

    $results = app(BoardGameGeek::class)->search('games');

    expect($results)->toHaveCount(20);
    expect($results[0])->toBe(['id' => 3, 'name' => 'Game 3', 'year' => null]);
});

test('empty search results are cached without an error', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('<items total="0"/>')]);

    expect(app(BoardGameGeek::class)->search('unknown'))->toBe([]);
    expect(app(BoardGameGeek::class)->search('unknown'))->toBe([]);

    Http::assertSentCount(1);
});

test('imports game details once and reuses the local catalog', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/thing*' => Http::response(bggGameXml())]);

    $game = app(BoardGameGeek::class)->import(295947);
    config(['services.bgg.token' => null]);
    $again = app(BoardGameGeek::class)->import(295947);

    expect($again->id)->toBe($game->id);
    expect($game->bggUrl())->toBe('https://boardgamegeek.com/boardgame/295947');
    $this->assertDatabaseHas('games', ['bgg_id' => 295947, 'name' => 'Cascadia', 'year_published' => 2021,
        'thumbnail_url' => 'https://cf.geekdo-images.com/cover.jpg', 'min_players' => 1, 'max_players' => 4, 'playing_time' => 45]);
    Http::assertSentCount(1);
});

test('missing optional metadata stays unknown', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/thing*' => Http::response('<items><item type="boardgame" id="295947"><name type="primary" value="Cascadia"/><minplayers value="0"/><maxplayers value="-1"/><playingtime value="unknown"/></item></items>')]);

    app(BoardGameGeek::class)->import(295947);

    $this->assertDatabaseHas('games', ['bgg_id' => 295947, 'thumbnail_url' => null, 'min_players' => null, 'max_players' => null, 'playing_time' => null, 'year_published' => null]);
});

test('rejects unsafe thumbnail URLs without losing the game', function (string $url) {
    Http::fake(['boardgamegeek.com/xmlapi2/thing*' => Http::response(bggGameXml($url))]);

    $game = app(BoardGameGeek::class)->import(295947);

    expect($game->thumbnail_url)->toBeNull();
})->with(['javascript:alert(1)', 'http://cf.geekdo-images.com/a.jpg', 'https://evil.example/a.jpg', 'https://cf.geekdo-images.com.evil.example/a.jpg', 'https://user:pass@cf.geekdo-images.com/a.jpg', 'https://cf.geekdo-images.com:444/a.jpg']);

test('unavailable API responses leave the catalog untouched', function (int $status, string $body) {
    Http::fake(['boardgamegeek.com/xmlapi2/thing*' => Http::response($body, $status)]);

    expect(fn () => app(BoardGameGeek::class)->import(295947))->toThrow(ValidationException::class, 'BoardGameGeek search is unavailable');

    $this->assertDatabaseCount('games', 0);
})->with([
    'unauthorized' => [401, 'Unauthorized'], 'queued' => [202, '<items/>'], 'throttled' => [429, 'Busy'],
    'server failure' => [503, 'Busy'], 'redirect' => [302, ''], 'malformed XML' => [200, '<items>'],
    'upstream error' => [200, '<items><error message="Oops"/></items>'], 'unexpected root' => [200, '<html/>'],
    'external entity' => [200, '<!DOCTYPE items [<!ENTITY local SYSTEM "file:///etc/passwd">]><items>&local;</items>'],
    'missing item' => [200, '<items/>'], 'wrong item' => [200, '<items><item type="boardgame" id="1"><name value="Other"/></item></items>'],
    'wrong type' => [200, '<items><item type="videogame" id="295947"><name value="Other"/></item></items>'],
    'missing name' => [200, '<items><item type="boardgame" id="295947"/></items>'],
]);

test('connection failures offer manual entry without exposing credentials', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::failedConnection()]);

    expect(fn () => app(BoardGameGeek::class)->search('Cascadia'))->toThrow(ValidationException::class, 'enter the game manually');
});

test('missing token avoids outbound requests', function () {
    config(['services.bgg.token' => null]);
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response(bggSearchXml())]);

    expect(fn () => app(BoardGameGeek::class)->search('Cascadia'))->toThrow(ValidationException::class);

    Http::assertNothingSent();
});

test('global request spacing protects BGG across different queries', function () {
    $this->freezeTime();
    Sleep::fake(true, true);
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('<items/>')]);
    app(BoardGameGeek::class)->search('Cascadia');

    expect(app(BoardGameGeek::class)->search('Wingspan'))->toBe([]);

    Http::assertSentCount(2);
    Sleep::assertSequence([Sleep::for(5000)->milliseconds()]);
});

test('failed responses can be retried after the cooldown', function () {
    $this->freezeTime();
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::sequence()->push('Busy', 503)->push(bggSearchXml())]);
    expect(fn () => app(BoardGameGeek::class)->search('Cascadia'))->toThrow(ValidationException::class);
    $this->travel(6)->seconds();

    expect(app(BoardGameGeek::class)->search('Cascadia'))->toHaveCount(2);

    Http::assertSentCount(2);
});

test('oversized XML responses do not enter the catalog', function () {
    Http::fake(['boardgamegeek.com/xmlapi2/thing*' => Http::response('<items>'.str_repeat(' ', 2_000_000).'</items>')]);

    expect(fn () => app(BoardGameGeek::class)->import(295947))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('games', 0);
});

test('upstream rate limits pause every endpoint while cached searches remain usable', function (int $status, string $retryAfter, int $delay) {
    $this->travelTo('2026-12-11 12:00:00 UTC');
    Http::fake([
        'boardgamegeek.com/xmlapi2/search*' => Http::sequence()->push(bggSearchXml())->push('Busy', $status, ['Retry-After' => $retryAfter])->push(bggSearchXml()),
        'boardgamegeek.com/xmlapi2/thing*' => Http::response(bggGameXml()),
    ]);
    $bgg = app(BoardGameGeek::class);
    $bgg->search('Cascadia');
    $this->travel(6)->seconds();

    expect(fn () => $bgg->search('Wingspan'))->toThrow(ValidationException::class);
    expect($bgg->search('cascadia'))->toHaveCount(2);
    expect(fn () => $bgg->import(295947))->toThrow(ValidationException::class);
    Http::assertSentCount(2);
    $this->travel($delay)->seconds();
    expect($bgg->search('Wingspan'))->toHaveCount(2);
    Http::assertSentCount(3);
})->with([
    'seconds' => [429, '120', 120],
    'HTTP date' => [429, 'Fri, 11 Dec 2026 12:02:06 GMT', 120],
    'missing header' => [429, '', 60],
    'invalid header' => [429, 'invalid', 60],
    'server asks to wait' => [503, '90', 90],
]);

test('search combines duplicate base game and expansion matches before limiting results', function () {
    $items = '';
    for ($id = 1; $id <= 21; $id++) {
        $item = '<item type="boardgameexpansion" id="'.$id.'"><name value="Expansion '.$id.'"/></item>';
        $items .= $item.$item;
    }
    Http::fake(['boardgamegeek.com/xmlapi2/search*' => Http::response('<items>'.$items.'</items>')]);

    $results = app(BoardGameGeek::class)->search('Expansions');

    expect(array_column($results, 'id'))->toBe(range(1, 20));
});
