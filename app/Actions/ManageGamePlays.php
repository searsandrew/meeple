<?php

namespace App\Actions;

use App\Models\Game;
use App\Models\GameNight;
use App\Models\GamePlay;
use App\Models\PlayOutcome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type PlayerInput array{id: int|null, userId: int|null, selected: bool, score: string, winner: bool}
 * @phpstan-type PlayInput array{gameId: int|string|null, gameName: string, playedAt: string, outcome: string, notes: string, players: list<PlayerInput>}
 */
class ManageGamePlays
{
    /** @param PlayInput $data */
    public function save(GameNight $gameNight, User $host, array $data, ?int $playId = null, ?int $revision = null): void
    {
        DB::transaction(function () use ($gameNight, $host, $data, $playId, $revision): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($host)->authorize('logPlays', $event);
            $play = $playId === null ? new GamePlay : $event->plays()->lockForUpdate()->findOrFail($playId);
            if ($playId !== null && $play->revision !== $revision) {
                throw ValidationException::withMessages(['play' => __('These results changed while you were editing. Reopen the play to use the latest results.')]);
            }
            if ($play->exists && $play->scorecard()->exists()) {
                throw ValidationException::withMessages(['play' => __('Reopen the linked scorecard to correct these results.')]);
            }
            $data['gameName'] = trim($data['gameName']);
            $data = Validator::make($data, [
                'gameId' => ['nullable', 'integer', 'exists:games,id'],
                'gameName' => ['nullable', 'required_without:gameId', 'string', 'max:255'],
                'playedAt' => ['required', 'date_format:Y-m-d\TH:i'],
                'outcome' => ['required', Rule::enum(PlayOutcome::class)],
                'notes' => ['nullable', 'string', 'max:2000'],
                'players' => ['required', 'array', 'min:1', 'max:100'],
                'players.*.id' => ['nullable', 'integer'],
                'players.*.userId' => ['nullable', 'integer'],
                'players.*.selected' => ['required', 'boolean'],
                'players.*.score' => ['nullable', 'numeric', 'decimal:0,2', 'between:-9999999999.99,9999999999.99'],
                'players.*.winner' => ['required', 'boolean'],
            ])->validate();
            $playedAt = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['playedAt'], $event->timezone);
            if (! $playedAt || $playedAt->format('Y-m-d\TH:i') !== $data['playedAt'] || $playedAt->lt($event->starts_at) || $playedAt->gt(now())) {
                throw ValidationException::withMessages(['playedAt' => __('Choose a valid time between the event start and now, in the event timezone.')]);
            }
            $outcome = PlayOutcome::from($data['outcome']);
            $eligibleIds = $event->eligiblePlayers()->modelKeys();
            $existing = $play->exists ? $play->participants()->get()->keyBy('id') : collect();
            $players = [];
            $identities = [];
            foreach ($data['players'] as $row) {
                if (! $row['selected']) {
                    continue;
                }
                $old = filled($row['id'] ?? null) ? $existing->get((int) $row['id']) : null;
                if (filled($row['id'] ?? null) && $old === null) {
                    throw ValidationException::withMessages(['players' => __('Choose players from this play or the confirmed attendees.')]);
                }
                $userId = $old !== null ? $old->user_id : ($row['userId'] ?? null);
                if ($old === null && ($userId === null || ! in_array((int) $userId, $eligibleIds, true))) {
                    throw ValidationException::withMessages(['players' => __('Only the host and confirmed attendees can join a new play.')]);
                }
                $identity = $userId === null ? 'deleted-'.$old->id : 'user-'.$userId;
                if (in_array($identity, $identities, true)) {
                    throw ValidationException::withMessages(['players' => __('Select each player only once.')]);
                }
                $identities[] = $identity;
                $players[] = ['user_id' => $userId, 'score' => filled($row['score'] ?? null) ? $row['score'] : null,
                    'is_winner' => $outcome === PlayOutcome::Competitive ? (bool) $row['winner'] : $outcome === PlayOutcome::CooperativeWin];
            }
            if ($players === []) {
                throw ValidationException::withMessages(['players' => __('Select at least one player.')]);
            }
            if ($outcome === PlayOutcome::Competitive && ! collect($players)->contains('is_winner', true)) {
                throw ValidationException::withMessages(['players' => __('Select a winner, or select all players who tied for the win.')]);
            }
            $key = 'game-plays:'.$host->id;
            if (! $play->exists && RateLimiter::tooManyAttempts($key, 20)) {
                throw ValidationException::withMessages(['play' => __('Please wait a minute before logging more plays.')]);
            }
            $game = filled($data['gameId'] ?? null) ? Game::query()->availableTo($host)->whereKey($data['gameId'])->firstOrFail() : null;
            $play->fill(['game_name' => $game === null ? $data['gameName'] : $game->name, 'played_at' => $playedAt->utc(), 'outcome' => $outcome, 'notes' => trim($data['notes'] ?? '')]);
            $play->gameNight()->associate($event);
            $play->game()->associate($game);
            $play->revision = $play->exists ? $play->revision + 1 : 1;
            $play->save();
            $play->participants()->delete();
            $play->participants()->createMany($players);
            if ($playId === null) {
                RateLimiter::hit($key, 60);
            }
        }, 5);
    }
}
