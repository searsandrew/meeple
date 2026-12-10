<?php

use App\Actions\GroupPlayStats;
use App\Models\GamePlay;
use App\Models\GamePlayParticipant;
use App\Models\Group;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @phpstan-import-type Filters from GroupPlayStats
 * @phpstan-import-type Report from GroupPlayStats
 */
new #[Title('Group stats')] class extends Component {
    use WithPagination;

    protected GroupPlayStats $stats;

    public function boot(GroupPlayStats $stats): void
    {
        $this->stats = $stats;
    }

    #[Locked]
    public int $groupId;
    public string $game = '';
    public string $player = '';
    public string $from = '';
    public string $to = '';
    /** @var Filters */
    #[Locked]
    public array $filters = ['game' => '', 'player' => '', 'from' => '', 'to' => ''];

    public function mount(Group $group): void
    {
        $this->authorize('view', $group);
        $this->groupId = $group->id;
    }

    #[Computed]
    public function group(): Group
    {
        $group = Group::query()->findOrFail($this->groupId);
        $this->authorize('view', $group);

        return $group;
    }

    /** @return Report */
    #[Computed]
    public function report(): array
    {
        return $this->stats->summarize($this->group, Auth::user(), $this->filters);
    }

    /** @return LengthAwarePaginator<int, GamePlay> */
    #[Computed]
    public function results(): LengthAwarePaginator
    {
        return $this->stats->query($this->group, Auth::user(), $this->filters)
            ->with(['gameNight', 'participants.user'])->orderByDesc('played_at')->orderByDesc('id')->paginate(15);
    }

    #[Computed]
    public function gameOptions(): array
    {
        return GamePlay::query()->whereHas('gameNight', fn ($query) => $query->where('group_id', $this->group->id))
            ->select('game_name')->distinct()->orderBy('game_name')->pluck('game_name')->all();
    }

    #[Computed]
    public function playerOptions(): \Illuminate\Database\Eloquent\Collection
    {
        return User::query()->whereIn('id', GamePlayParticipant::query()->select('user_id')
            ->whereHas('gamePlay.gameNight', fn ($query) => $query->where('group_id', $this->group->id)))
            ->orderBy('name')->orderBy('id')->get();
    }

    public function apply(GroupPlayStats $stats): void
    {
        $filters = ['game' => $this->game, 'player' => $this->player, 'from' => $this->from, 'to' => $this->to];
        $stats->query($this->group, Auth::user(), $filters);
        $this->filters = $filters;
        $this->resetPage();
        $this->resetValidation();
        unset($this->report, $this->results);
    }

    public function clear(): void
    {
        $this->reset('game', 'player', 'from', 'to', 'filters');
        $this->resetPage();
        $this->resetValidation();
        unset($this->report, $this->results);
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-6">
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('groups.show', $this->group)" wire:navigate>{{ $this->group->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Stats') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>
    <div>
        <flux:heading size="xl" level="1">{{ __('Group stats & friendly competition') }}</flux:heading>
        <flux:text>{{ __('Counted from recorded plays in this group. Competitive sole wins and tied wins are separate; cooperative results are shared outcomes.') }}</flux:text>
    </div>
    <flux:card>
        <form wire:submit="apply" class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <flux:select wire:model="game" :label="__('Game')"><flux:select.option value="">{{ __('All games') }}</flux:select.option>
                    @foreach ($this->gameOptions as $name)<flux:select.option :value="$name" wire:key="stats-game-{{ md5($name) }}">{{ $name }}</flux:select.option>@endforeach
                </flux:select>
                <flux:select wire:model="player" :label="__('Player')"><flux:select.option value="">{{ __('All players') }}</flux:select.option>
                    @foreach ($this->playerOptions as $user)<flux:select.option :value="$user->id" wire:key="stats-player-{{ $user->id }}">{{ $user->name }}</flux:select.option>@endforeach
                </flux:select>
                <flux:input wire:model="from" type="date" :label="__('From (UTC date)')" />
                <flux:input wire:model="to" type="date" :label="__('Through (UTC date)')" />
            </div>
            <div class="flex flex-wrap gap-3"><flux:button type="submit" variant="primary">{{ __('Apply filters') }}</flux:button><flux:button type="button" wire:click="clear">{{ __('Clear filters') }}</flux:button></div>
        </form>
    </flux:card>
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach (['plays' => __('Plays'), 'competitive' => __('Competitive plays'), 'coopWins' => __('Cooperative wins'), 'coopLosses' => __('Cooperative losses')] as $key => $label)
            <flux:card wire:key="stats-total-{{ $key }}"><flux:text>{{ $label }}</flux:text><flux:heading size="xl">{{ $this->report['totals'][$key] }}</flux:heading></flux:card>
        @endforeach
    </div>
    @foreach (['players' => __('Player standings'), 'games' => __('Games played')] as $section => $heading)
        <flux:card wire:key="stats-section-{{ $section }}" class="min-w-0 space-y-3">
            <flux:heading size="lg" level="2">{{ $heading }}</flux:heading>
            <flux:text>{{ $section === 'players' ? __('Ordered by sole wins, tied wins, then plays. A player filter shows only that player’s standings. Deleted accounts are omitted from standings; their recorded results still count for games.') : __('Ordered by plays. Each game session counts once, regardless of player count. BGG games and manually named games are tracked separately.') }}</flux:text>
            <div class="overflow-x-auto">
                <flux:table>
                    <flux:table.columns>
                        @foreach ([$section === 'players' ? __('Player') : __('Game'), __('Plays'), $section === 'players' ? __('Sole wins') : __('Sole-win games'), $section === 'players' ? __('Tied wins') : __('Tied games'), __('Co-op wins'), __('Co-op losses')] as $column)
                            <flux:table.column wire:key="{{ $section }}-column-{{ $loop->index }}">{{ $column }}</flux:table.column>
                        @endforeach
                    </flux:table.columns>
                    <flux:table.rows>
                        @forelse ($this->report[$section] as $key => $row)
                            <flux:table.row wire:key="stats-row-{{ $section }}-{{ md5((string) $key) }}">
                                <flux:table.cell class="max-w-64 whitespace-normal! break-words">{{ $row['name'] }} @if ($section === 'games') <flux:badge size="sm">{{ str_starts_with((string) $key, 'bgg:') ? __('BGG') : __('Manual') }}</flux:badge> @endif</flux:table.cell>
                                @foreach (['plays', 'wins', 'ties', 'coopWins', 'coopLosses'] as $metric)<flux:table.cell>{{ $row[$metric] }}</flux:table.cell>@endforeach
                            </flux:table.row>
                        @empty
                            <flux:table.row><flux:table.cell colspan="6">{{ __('No recorded results match these filters.') }}</flux:table.cell></flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </div>
        </flux:card>
    @endforeach
    <flux:card class="space-y-4">
        <flux:heading size="lg" level="2">{{ __('Recorded results') }}</flux:heading>
        <flux:text>{{ __('Player filters select games that person played. Full game results remain visible here so ties and shared outcomes can be checked.') }}</flux:text>
        @forelse ($this->results as $play)
            <div wire:key="stats-result-{{ $play->id }}" class="space-y-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                <flux:heading class="break-words">{{ $play->game_name }}</flux:heading>
                <flux:text>{{ $play->played_at->utc()->format('M j, Y · g:i A') }} UTC · {{ $play->outcome->label() }}</flux:text>
                @foreach ($play->participants as $participant)
                    <flux:text wire:key="stats-participant-{{ $participant->id }}" class="break-words">{{ $participant->user?->name ?? __('Deleted player') }} · {{ $participant->score ?? __('No score') }} @if ($play->outcome === \App\Models\PlayOutcome::Competitive && $participant->is_winner) · {{ __('Winner') }} @endif</flux:text>
                @endforeach
                <flux:link :href="route('game-nights.show', $play->gameNight)" wire:navigate>{{ __('View game night') }}</flux:link>
            </div>
        @empty
            <flux:text>{{ __('No recorded results match these filters.') }}</flux:text>
        @endforelse
        <flux:pagination :paginator="$this->results" />
    </flux:card>
    @if (collect($this->report['games'])->keys()->contains(fn ($key) => str_starts_with($key, 'bgg:')))<x-bgg-attribution />@endif
</section>
