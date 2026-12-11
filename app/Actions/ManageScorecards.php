<?php

namespace App\Actions;

use App\Models\Game;
use App\Models\GameNight;
use App\Models\GamePlay;
use App\Models\PlayOutcome;
use App\Models\Scorecard;
use App\Models\ScorecardEntry;
use App\Models\ScorecardTemplate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** @phpstan-import-type Layout from ScorecardLayouts */
class ManageScorecards
{
    public function __construct(private ScorecardLayouts $layouts) {}

    /** @param Layout $definition */
    public function saveTemplate(GameNight $event, User $host, array $definition): ScorecardTemplate
    {
        $event = GameNight::query()->findOrFail($event->id);
        Gate::forUser($host)->authorize('logPlays', $event);
        $definition = $this->layouts->validate($definition);
        $this->limit($host, 'templates');
        $template = new ScorecardTemplate(['name' => $definition['name'], 'definition' => $definition]);
        $template->group_id = $event->group_id;
        $template->author()->associate($host);
        $template->game_name = $definition['gameName'];
        $template->save();

        return $template;
    }

    /** @param list<int> $userIds */
    public function create(GameNight $event, User $host, string $layout, array $userIds, string $playedAt, ?int $gameId = null): Scorecard
    {
        return DB::transaction(function () use ($event, $host, $layout, $userIds, $playedAt, $gameId): Scorecard {
            $event = GameNight::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($host)->authorize('logPlays', $event);
            Validator::make(['userIds' => $userIds, 'playedAt' => $playedAt, 'gameId' => $gameId], [
                'userIds' => ['required', 'array', 'list', 'min:1', 'max:100'], 'userIds.*' => ['required', 'integer', 'distinct'],
                'playedAt' => ['required', 'date_format:Y-m-d\TH:i'], 'gameId' => ['nullable', 'integer', 'exists:games,id'],
            ])->validate();
            $eligiblePlayers = $event->eligiblePlayers();
            if (array_diff($userIds, $eligiblePlayers->modelKeys()) !== []) {
                throw ValidationException::withMessages(['userIds' => __('Choose only the host and confirmed attendees.')]);
            }
            if (! str_starts_with($layout, 'saved:')) {
                throw ValidationException::withMessages(['layout' => __('Choose a saved scorecard design from the directory.')]);
            }
            $definition = ScorecardTemplate::query()->availableTo($host, $event->group_id)
                ->whereKey(substr($layout, 6))->firstOrFail()->definition;
            $definition = $this->layouts->validate($definition);
            $time = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $playedAt, $event->timezone);
            if (! $time || $time->format('Y-m-d\TH:i') !== $playedAt || $time->lt($event->starts_at) || $time->gt(now())) {
                throw ValidationException::withMessages(['playedAt' => __('Choose a valid time between the event start and now, in the event timezone.')]);
            }
            $game = $gameId === null ? null : Game::query()->availableTo($host)->findOrFail($gameId);
            $this->limit($host, 'cards');
            $card = new Scorecard(['game_name' => $game === null ? $definition['gameName'] : $game->name, 'definition' => $definition, 'played_at' => $time->utc()]);
            $card->gameNight()->associate($event);
            $card->game_id = $game?->id;
            $card->revision = 1;
            $card->save();
            foreach ($eligiblePlayers->whereIn('id', $userIds) as $player) {
                $entry = new ScorecardEntry;
                $entry->user()->associate($player);
                $card->entries()->save($entry);
            }

            return $card;
        }, 5);
    }

    /** @param list<string> $scores */
    public function submit(Scorecard $card, User $actor, int $entryId, array $scores, int|string|null $tieValue, int $revision): void
    {
        DB::transaction(function () use ($card, $actor, $entryId, $scores, $tieValue, $revision): void {
            $card = $this->lock($card);
            Gate::forUser($actor)->authorize('enterScores', $card);
            $entry = $card->entries()->lockForUpdate()->findOrFail($entryId);
            abort_unless($card->gameNight->host_id === $actor->id || $entry->user_id === $actor->id, 403);
            if ($entry->revision !== $revision) {
                throw ValidationException::withMessages(['scores' => __('This score changed. Reopen the player’s entry before saving.')]);
            }
            Validator::make(['tieValue' => $tieValue], [
                'tieValue' => [$card->definition['tieLabel'] !== '' ? 'required' : 'nullable', 'integer', 'min:0', 'max:1000000'],
            ])->validate();
            $entry->scores = $this->layouts->score($card->definition, $scores);

            $inputs = $this->layouts->inputs($card->definition);
            $entry->inputs = array_map(fn (int $index): string => $inputs[$index]['integer'] ? (string) (int) $scores[$index] : $this->layouts->points($this->layouts->cents($scores[$index])), array_keys($scores));
            $entry->fill(['tie_value' => $card->definition['tieLabel'] === '' ? null : (int) $tieValue]);
            $entry->revision++;
            $entry->save();
            $card->increment('revision');
        }, 5);
    }

    /** @return array<int, array{total: string|null, winner: bool}> */
    public function results(Scorecard $card): array
    {
        $results = [];
        $totals = [];
        $complete = true;
        foreach ($card->entries as $entry) {
            $ready = $entry->scores !== null && count($entry->scores) === count($card->definition['categories'])
                && ($card->definition['tieLabel'] === '' || $entry->tie_value !== null);
            $complete = $complete && $ready;
            $total = $ready ? array_sum(array_map($this->layouts->cents(...), $entry->scores)) : null;
            $results[$entry->id] = ['total' => $total === null ? null : $this->layouts->points($total), 'winner' => false];
            if ($total !== null) {
                $totals[$entry->id] = $total;
            }
        }
        if (! $complete || $totals === []) {
            return $results;
        }
        $best = $card->definition['direction'] === 'highest' ? max($totals) : min($totals);
        $winners = array_keys(array_filter($totals, fn (int $total): bool => $total === $best));
        if (count($winners) > 1 && $card->definition['tieLabel'] !== '') {
            $ties = $card->entries->whereIn('id', $winners)->pluck('tie_value', 'id')->all();
            if ($ties !== []) {
                $bestTie = $card->definition['tieDirection'] === 'highest' ? max($ties) : min($ties);
                $winners = array_keys(array_filter($ties, fn ($value): bool => $value === $bestTie));
            }
        }
        foreach ($results as $id => $result) {
            $results[$id] = ['total' => $result['total'], 'winner' => in_array($id, $winners, true)];
        }

        return $results;
    }

    public function finalize(Scorecard $card, User $host, int $revision): GamePlay
    {
        return DB::transaction(function () use ($card, $host, $revision): GamePlay {
            $card = $this->lock($card);
            Gate::forUser($host)->authorize('manage', $card);
            if ($card->finalized_at !== null) {
                return $card->gamePlay()->firstOrFail();
            }
            $this->checkRevision($card, $revision);
            $card->load('entries');
            $results = $this->results($card);
            if ($results === [] || collect($results)->contains(fn (array $result): bool => $result['total'] === null)) {
                throw ValidationException::withMessages(['scorecard' => __('Every player must save all scoring inputs and the tie-breaker before finalizing.')]);
            }
            $play = $card->game_play_id === null ? new GamePlay : $card->gamePlay()->lockForUpdate()->firstOrFail();
            $play->fill(['game_name' => $card->game_name, 'played_at' => $card->played_at, 'outcome' => PlayOutcome::Competitive]);
            $play->gameNight()->associate($card->gameNight);
            $play->game_id = $card->game_id;
            $play->revision = $play->exists ? $play->revision + 1 : 1;
            $play->save();
            $play->participants()->delete();
            foreach ($card->entries as $entry) {
                $play->participants()->create(['user_id' => $entry->user_id, 'score' => $results[$entry->id]['total'], 'is_winner' => $results[$entry->id]['winner']]);
            }
            $card->gamePlay()->associate($play);
            $card->finalized_at = now();
            $card->revision++;
            $card->save();
            $card->entries()->increment('revision');

            return $play;
        }, 5);
    }

    public function reopen(Scorecard $card, User $host, int $revision): void
    {
        DB::transaction(function () use ($card, $host, $revision): void {
            $card = $this->lock($card);
            Gate::forUser($host)->authorize('manage', $card);
            $this->checkRevision($card, $revision);
            if ($card->finalized_at !== null) {
                $card->finalized_at = null;
                $card->revision++;
                $card->save();
            }
        }, 5);
    }

    private function lock(Scorecard $card): Scorecard
    {
        GameNight::query()->whereKey($card->game_night_id)->lockForUpdate()->firstOrFail();

        return Scorecard::query()->lockForUpdate()->findOrFail($card->id);
    }

    private function checkRevision(Scorecard $card, int $revision): void
    {
        if ($card->revision !== $revision) {
            throw ValidationException::withMessages(['scorecard' => __('Scores changed since your last review. Refresh the scorecard and review the latest totals.')]);
        }
    }

    private function limit(User $user, string $kind): void
    {
        $key = 'scorecards:'.$kind.':'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw ValidationException::withMessages(['scorecard' => __('Please wait a minute before creating more scorecards or layouts.')]);
        }
        RateLimiter::hit($key, 60);
    }
}
