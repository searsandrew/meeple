<?php

namespace App\Actions;

use App\Models\GamePlay;
use App\Models\Group;
use App\Models\PlayOutcome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * @phpstan-type Filters array{game: string, player: string, from: string, to: string}
 * @phpstan-type StatsRow array{name: string, plays: int, competitive: int, wins: int, ties: int, coopWins: int, coopLosses: int}
 * @phpstan-type Report array{totals: StatsRow, games: array<string, StatsRow>, players: array<int, StatsRow>}
 */
class GroupPlayStats
{
    /**
     * @param  Filters  $filters
     * @return Builder<GamePlay>
     */
    public function query(Group $group, User $user, array $filters): Builder
    {
        Gate::forUser($user)->authorize('view', $group);
        Validator::make($filters, [
            'game' => ['nullable', 'string', 'max:255'], 'player' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($filters['from'] !== '' ? ['after_or_equal:from'] : [])],
        ])->validate();

        return GamePlay::query()->whereHas('gameNight', fn ($query) => $query->where('group_id', $group->id))
            ->when($filters['game'] !== '', fn ($query) => $query->where('game_name', $filters['game']))
            ->when($filters['player'] !== '', fn ($query) => $query->whereHas('participants', fn ($players) => $players->where('user_id', $filters['player'])))
            ->when($filters['from'] !== '', fn ($query) => $query->where('played_at', '>=', CarbonImmutable::parse($filters['from'], 'UTC')->startOfDay()))
            ->when($filters['to'] !== '', fn ($query) => $query->where('played_at', '<', CarbonImmutable::parse($filters['to'], 'UTC')->addDay()->startOfDay()));
    }

    /**
     * @param  Filters  $filters
     * @return Report
     */
    public function summarize(Group $group, User $user, array $filters): array
    {
        $totals = $this->row('All games');
        $games = [];
        $players = [];
        foreach ($this->query($group, $user, $filters)->with('participants.user')->lazyById(100) as $play) {
            $key = $play->game_id === null ? 'manual:'.mb_strtolower(trim($play->game_name)) : 'bgg:'.$play->game_id;
            $games[$key] ??= $this->row($play->game_name);
            $winners = $play->participants->where('is_winner', true)->count();
            $this->count($totals, $play->outcome, $winners === 1, $winners > 1);
            $this->count($games[$key], $play->outcome, $winners === 1, $winners > 1);
            foreach ($play->participants as $participant) {
                if ($participant->user === null || ($filters['player'] !== '' && (int) $filters['player'] !== $participant->user_id)) {
                    continue;
                }
                $playerId = $participant->user->id;
                $players[$playerId] ??= $this->row($participant->user->name);
                $this->count($players[$playerId], $play->outcome, $participant->is_winner && $winners === 1, $participant->is_winner && $winners > 1);
            }
        }
        uasort($players, fn (array $a, array $b): int => $b['wins'] <=> $a['wins'] ?: $b['ties'] <=> $a['ties'] ?: $b['plays'] <=> $a['plays'] ?: strcasecmp($a['name'], $b['name']));
        uasort($games, fn (array $a, array $b): int => $b['plays'] <=> $a['plays'] ?: strcasecmp($a['name'], $b['name']));

        return ['totals' => $totals, 'games' => $games, 'players' => $players];
    }

    /** @return StatsRow */
    private function row(string $name): array
    {
        return ['name' => $name, 'plays' => 0, 'competitive' => 0, 'wins' => 0, 'ties' => 0, 'coopWins' => 0, 'coopLosses' => 0];
    }

    /** @param StatsRow $row */
    private function count(array &$row, PlayOutcome $outcome, bool $soleWin, bool $tiedWin): void
    {
        $row['plays']++;
        if ($outcome === PlayOutcome::Competitive) {
            $row['competitive']++;
            $row['wins'] += (int) $soleWin;
            $row['ties'] += (int) $tiedWin;
        } elseif ($outcome === PlayOutcome::CooperativeWin) {
            $row['coopWins']++;
        } else {
            $row['coopLosses']++;
        }
    }
}
