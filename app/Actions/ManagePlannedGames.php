<?php

namespace App\Actions;

use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManagePlannedGames
{
    /** @param list<int> $gameIds */
    public function save(GameNight $event, User $host, array $gameIds, string $games): void
    {
        DB::transaction(function () use ($event, $host, $gameIds, $games): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($host)->authorize('editGames', $event);
            $games = trim($games);
            Validator::make(compact('gameIds', 'games'), [
                'gameIds' => ['array', 'list', 'max:20'],
                'gameIds.*' => ['integer', 'distinct', Rule::exists('games', 'id')->where(fn ($query) => $query->whereIn('id', Game::query()->availableTo($host)->select('id')))],
                'games' => ['nullable', 'string', 'max:2000'],
            ])->validate();
            $lines = preg_split('/\R/u', $games) ?: [];
            if (count($lines) > 20 || collect($lines)->contains(fn (string $line): bool => mb_strlen(trim($line)) > 255)) {
                throw ValidationException::withMessages(['games' => __('Enter up to 20 game names, with up to 255 characters per line.')]);
            }
            $this->assertRetained($event, $gameIds, $games);
            $before = ['game_ids' => $event->selectedGames()->pluck('games.id')->all(), 'games' => $event->games];
            app(ManageGameLibrary::class)->addFromEvent($host, $games);
            $changes = $event->selectedGames()->sync($gameIds);
            if ($games === ($event->games ?? '') && $changes['attached'] === [] && $changes['detached'] === []) {
                return;
            }
            $event->games = $games;
            $event->is_exception = $event->series_id !== null || $event->is_exception;
            $event->calendar_sequence++;
            $event->save();
            if ($event->starts_at->lte(now())) {
                AdminAuditLog::query()->create(['actor_id' => $host->id, 'user_id' => $host->id, 'action' => 'game_night_games_changed',
                    'reason' => __('Host changed planned games using an admin override.'),
                    'details' => ['game_night_id' => $event->id, 'title' => $event->title, 'before' => $before, 'after' => ['game_ids' => $gameIds, 'games' => $games]]]);
            }
            app(NotifyGameNightChanges::class)->send([$event], canceled: false);
        }, 5);
    }

    /** @return list<int> */
    public function lockedGameIds(GameNight $event): array
    {
        $names = $this->recordedNames($event);

        return array_values($event->selectedGames->filter(fn (Game $game): bool => in_array($this->key($game->name), $names, true))->map(fn (Game $game): int => $game->id)->all());
    }

    /** @param list<int> $gameIds */
    public function assertRetained(GameNight $event, array $gameIds, string $games): void
    {
        $oldNames = array_map($this->key(...), preg_split('/\R/u', (string) $event->games) ?: []);
        $selected = $event->selectedGames;
        $newNames = array_map($this->key(...), preg_split('/\R/u', $games) ?: []);
        foreach (Game::query()->whereIn('id', $gameIds)->get(['name']) as $game) {
            $newNames[] = $this->key($game->name);
        }
        foreach ($this->recordedNames($event) as $name) {
            $selectedGame = $selected->first(fn (Game $game): bool => $this->key($game->name) === $name);
            if (($selectedGame !== null && ! in_array($selectedGame->id, $gameIds, true)) || (in_array($name, $oldNames, true) && ! in_array($name, $newNames, true))) {
                throw ValidationException::withMessages(['gameIds' => __('Games already used in a score sheet or play record cannot be removed. Existing scores and results stay attached to their original game.')]);
            }
        }
    }

    /** @return list<string> */
    private function recordedNames(GameNight $event): array
    {
        return array_values($event->scorecards()->pluck('game_name')->concat($event->plays()->pluck('game_name'))
            ->concat(Game::query()->whereIn('id', $event->scorecards()->pluck('game_id')->concat($event->plays()->pluck('game_id'))->filter())->pluck('name'))->map($this->key(...))->unique()->values()->all());
    }

    private function key(string $name): string
    {
        return mb_strtolower(Str::squish($name));
    }
}
