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

/** @phpstan-type SearchResult array{id: int, name: string, year: int|null} */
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

        return Cache::remember('bgg:search:'.hash('sha256', mb_strtolower($query)), 3600, function () use ($query): array {
            $xml = $this->request('search', ['query' => $query, 'type' => 'boardgame,boardgameexpansion']);
            $results = [];
            foreach ($xml->item as $item) {
                $id = $this->number((string) $item['id']);
                $name = trim((string) $item->name['value']);
                if ($id === null || $name === '' || ! in_array((string) $item['type'], ['boardgame', 'boardgameexpansion'], true)) {
                    continue;
                }
                $results[] = ['id' => $id, 'name' => mb_substr($name, 0, 255), 'year' => $this->number((string) $item->yearpublished['value'])];
                if (count($results) === 20) {
                    break;
                }
            }

            return $results;
        });
    }

    public function import(int $id): Game
    {
        $existing = Game::query()->where('bgg_id', $id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $xml = $this->request('thing', ['id' => $id]);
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

    /** @param array<string, int|string> $parameters */
    private function request(string $endpoint, array $parameters): SimpleXMLElement
    {
        if (! $this->configured()) {
            $this->unavailable();
        }
        try {
            return Cache::lock('bgg:request-lock', 20)->block(1, function () use ($endpoint, $parameters): SimpleXMLElement {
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
    private function fetch(string $endpoint, array $parameters): SimpleXMLElement
    {
        try {
            $response = Http::withToken(config('services.bgg.token'))->accept('application/xml')
                ->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->get('https://boardgamegeek.com/xmlapi2/'.$endpoint, $parameters);
        } catch (ConnectionException) {
            $this->unavailable();
        }
        $body = $response->body();
        if ($response->status() !== 200 || strlen($body) > 2_000_000 || stripos($body, '<!DOCTYPE') !== false) {
            $this->unavailable();
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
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
