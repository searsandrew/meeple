<?php

namespace App\Actions;

use App\Models\Game;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;

/**
 * @phpstan-type SearchResult array{id: int, name: string, year: int|null}
 * @phpstan-type CollectionGame array{bgg_id: int, name: string, year_published: int|null, thumbnail_url: string|null, min_players: int|null, max_players: int|null, playing_time: int|null}
 */
class BoardGameGeek
{
    public function configured(): bool
    {
        return filled(config('services.bgg.token'));
    }

    /** @return list<SearchResult> */
    public function search(string $query): array
    {
        $query = trim($query);

        return Cache::remember('bgg:search:v2:'.hash('sha256', mb_strtolower($query)), 3600, function () use ($query): array {
            $xml = $this->request('search', ['query' => $query, 'type' => 'boardgame,boardgameexpansion']) ?? $this->unavailable();
            $results = [];
            foreach ($xml->item as $item) {
                $id = $this->number((string) $item['id']);
                $name = trim((string) $item->name['value']);
                if ($id === null || $name === '' || ! in_array((string) $item['type'], ['boardgame', 'boardgameexpansion'], true)) {
                    continue;
                }
                $results[$id] = ['id' => $id, 'name' => mb_substr($name, 0, 255), 'year' => $this->number((string) $item->yearpublished['value'])];
                if (count($results) === 20) {
                    break;
                }
            }

            return array_values($results);
        });
    }

    public function import(int $id): Game
    {
        $existing = Game::query()->where('bgg_id', $id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $xml = $this->request('thing', ['id' => $id]) ?? $this->unavailable();
        $item = $xml->item;
        if ($item === null || (string) $item['id'] !== (string) $id || ! in_array((string) $item['type'], ['boardgame', 'boardgameexpansion'], true)) {
            $this->unavailable();
        }
        $primary = $item->xpath('name[@type="primary"]');
        $name = trim((string) (($primary[0] ?? $item->name)['value']));
        if ($name === '') {
            $this->unavailable();
        }

        return Game::query()->firstOrCreate(['bgg_id' => $id], [
            'name' => mb_substr($name, 0, 255),
            'year_published' => $this->number((string) $item->yearpublished['value']),
            'thumbnail_url' => $this->imageUrl(trim((string) $item->thumbnail)),
            'min_players' => $this->number((string) $item->minplayers['value']),
            'max_players' => $this->number((string) $item->maxplayers['value']),
            'playing_time' => $this->number((string) $item->playingtime['value']),
        ]);
    }

    /** @return list<CollectionGame>|null */
    public function collection(string $username): ?array
    {
        $username = trim($username);
        $key = 'bgg:collection:'.hash('sha256', mb_strtolower($username));
        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }
        try {
            return Cache::lock($key.':lock', 20)->block(1, function () use ($key, $username): ?array {
                return Cache::remember($key, 3600, fn (): ?array => $this->fetchCollection($username));
            });
        } catch (LockTimeoutException) {
            $this->unavailable();
        }
    }

    /** @return list<CollectionGame>|null */
    private function fetchCollection(string $username): ?array
    {
        $xml = $this->request('collection', ['username' => $username, 'own' => 1, 'stats' => 1]);
        if ($xml === null) {
            return null;
        }
        if ((string) $xml['totalitems'] !== (string) count($xml->item)) {
            $this->unavailable();
        }
        $games = [];
        foreach ($xml->item as $item) {
            if (! in_array((string) $item->status['own'], ['0', '1'], true)) {
                $this->unavailable();
            }
            if ((string) $item->status['own'] !== '1') {
                continue;
            }
            $id = $this->number((string) $item['objectid']);
            $name = trim((string) $item->name);
            if ($id === null || $name === '' || ((string) $item['objecttype'] !== 'thing' || ! in_array((string) $item['subtype'], ['boardgame', 'boardgameexpansion'], true))) {
                $this->unavailable();
            }
            $games[$id] = [
                'bgg_id' => $id,
                'name' => mb_substr($name, 0, 255),
                'year_published' => $this->number((string) $item->yearpublished),
                'thumbnail_url' => $this->imageUrl(trim((string) $item->thumbnail)),
                'min_players' => $this->number((string) $item->stats['minplayers']),
                'max_players' => $this->number((string) $item->stats['maxplayers']),
                'playing_time' => $this->number((string) $item->stats['playingtime']),
            ];
        }

        return array_values($games);
    }

    /** @param array<string, int|string> $parameters */
    private function request(string $endpoint, array $parameters): ?SimpleXMLElement
    {
        if (! $this->configured()) {
            $this->unavailable();
        }
        try {
            return Cache::lock('bgg:request-lock', 20)->block(1, function () use ($endpoint, $parameters): ?SimpleXMLElement {
                if ((int) Cache::get('bgg:retry-after', 0) > now()->getTimestamp()) {
                    $this->unavailable();
                }
                $wait = max(0, min(5000, (int) Cache::get('bgg:last-request', 0) + 5000 - now()->getTimestampMs()));
                if ($wait > 0) {
                    Sleep::for($wait)->milliseconds();
                }
                Cache::put('bgg:last-request', now()->getTimestampMs(), 60);

                return $this->fetch($endpoint, $parameters);
            });
        } catch (LockTimeoutException) {
            $this->unavailable();
        }
    }

    /** @param array<string, int|string> $parameters */
    private function fetch(string $endpoint, array $parameters): ?SimpleXMLElement
    {
        try {
            $response = Http::withToken(config('services.bgg.token'))->accept('application/xml')
                ->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->get('https://boardgamegeek.com/xmlapi2/'.$endpoint, $parameters);
        } catch (ConnectionException) {
            $this->unavailable();
        }
        if ($response->status() === 429 || ($response->status() === 503 && $response->header('Retry-After') !== '')) {
            $retryAfter = $response->header('Retry-After');
            $delay = ctype_digit($retryAfter) ? (int) $retryAfter : max(0, (strtotime($retryAfter) ?: 0) - now()->getTimestamp());
            $delay = max(60, $delay);
            Cache::put('bgg:retry-after', now()->getTimestamp() + $delay, $delay);
            $this->unavailable();
        }
        if ($endpoint === 'collection' && $response->status() === 202) {
            return null;
        }
        $body = $response->body();
        if ($response->status() !== 200 || strlen($body) > ($endpoint === 'collection' ? 20_000_000 : 2_000_000) || stripos($body, '<!DOCTYPE') !== false) {
            $this->unavailable();
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($endpoint === 'collection' && $xml !== false && $xml->getName() === 'errors') {
            throw ValidationException::withMessages(['bggUsername' => __('BGG could not find that public collection. Check the username and try again.')]);
        }
        if ($xml === false || $xml->getName() !== 'items' || isset($xml->error)) {
            $this->unavailable();
        }

        return $xml;
    }

    private function number(string $value): ?int
    {
        return ctype_digit($value) && (int) $value > 0 && (int) $value <= 2_000_000_000 ? (int) $value : null;
    }

    private function imageUrl(string $url): ?string
    {
        $parts = parse_url($url);

        return $parts !== false && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') === 'cf.geekdo-images.com'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
                ? mb_substr($url, 0, 2000) : null;
    }

    private function unavailable(): never
    {
        throw ValidationException::withMessages(['bggSearch' => __('BoardGameGeek search is unavailable right now. Try again later or enter the game manually.')]);
    }
}
