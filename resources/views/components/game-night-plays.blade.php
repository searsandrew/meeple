<?php

use App\Actions\ManageGamePlays;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\GamePlay;
use App\Models\PlayOutcome;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

/** @phpstan-import-type PlayerInput from ManageGamePlays */
new class extends Component {
    use WithPagination;

    #[Locked]
    public int $gameNightId;
    #[Locked]
    public ?int $editingPlayId = null;
    #[Locked]
    public ?int $revision = null;
    public bool $showForm = false;
    public int|string|null $gameId = '';
    public string $gameName = '';
    public string $playedAt = '';
    public string $outcome = 'competitive';
    public string $notes = '';
    /** @var list<PlayerInput> */
    public array $players = [];

    public function mount(GameNight $gameNight): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $event = GameNight::query()->findOrFail($this->gameNightId);
        $this->authorize('view', $event);

        return $event;
    }

    /** @return LengthAwarePaginator<int, GamePlay> */
    #[Computed]
    public function plays(): LengthAwarePaginator
    {
        return $this->gameNight->plays()->with(['participants.user', 'scorecard'])->orderByDesc('played_at')->orderByDesc('id')->paginate(10, pageName: 'eventPlaysPage');
    }

    /** @return Collection<int, Game> */
    #[Computed]
    public function gameChoices(): Collection
    {
        $ids = $this->gameNight->selectedGames()->pluck('games.id')->merge(Auth::user()->collectionGames()->pluck('games.id'));
        if ($this->editingPlayId !== null) {
            $ids->push($this->gameNight->plays()->findOrFail($this->editingPlayId)->game_id);
        }

        return Game::query()->whereIn('id', $ids->filter()->unique())->orderBy('name')->orderBy('id')->get();
    }

    /** @return array<string, string> */
    #[Computed]
    public function playerNames(): array
    {
        $names = [];
        foreach ($this->gameNight->eligiblePlayers() as $user) {
            $names['user-'.$user->id] = $user->name;
        }
        if ($this->editingPlayId !== null) {
            foreach ($this->gameNight->plays()->findOrFail($this->editingPlayId)->participants()->with('user')->get() as $participant) {
                $names['participant-'.$participant->id] = $participant->user?->name ?? __('Deleted player');
            }
        }

        return $names;
    }

    public function newPlay(): void
    {
        $this->authorize('logPlays', $this->gameNight);
        $this->cancelEdit();
        $this->playedAt = now()->setTimezone($this->gameNight->timezone)->format('Y-m-d\TH:i');
        $this->players = $this->gameNight->eligiblePlayers()->map(fn ($user) => [
            'id' => null, 'userId' => $user->id, 'selected' => $user->id === Auth::id(), 'score' => '', 'winner' => false,
        ])->values()->all();
        $this->showForm = true;
    }

    public function edit(int $playId): void
    {
        $this->authorize('logPlays', $this->gameNight);
        $play = $this->gameNight->plays()->with('participants')->findOrFail($playId);
        $this->editingPlayId = $play->id;
        $this->revision = $play->revision;
        $this->gameId = $play->game_id ?? '';
        $this->gameName = $play->game_name;
        $this->playedAt = $play->played_at->setTimezone($this->gameNight->timezone)->format('Y-m-d\TH:i');
        $this->outcome = $play->outcome->value;
        $this->notes = $play->notes ?? '';
        $this->players = $play->participants->map(fn ($participant) => [
            'id' => $participant->id, 'userId' => $participant->user_id, 'selected' => true, 'score' => $participant->score ?? '', 'winner' => $participant->is_winner,
        ])->values()->all();
        foreach ($this->gameNight->eligiblePlayers()->whereNotIn('id', $play->participants->pluck('user_id')) as $user) {
            $this->players[] = ['id' => null, 'userId' => $user->id, 'selected' => false, 'score' => '', 'winner' => false];
        }
        $this->showForm = true;
        $this->resetValidation();
        unset($this->playerNames, $this->gameChoices);
    }

    public function save(ManageGamePlays $plays): void
    {
        $plays->save($this->gameNight, Auth::user(), [
            'gameId' => $this->gameId, 'gameName' => $this->gameName, 'playedAt' => $this->playedAt,
            'outcome' => $this->outcome, 'notes' => $this->notes, 'players' => $this->players,
        ], $this->editingPlayId, $this->revision);
        $this->cancelEdit();
        $this->resetPage('eventPlaysPage');
        unset($this->plays);
        Flux::toast(text: __('Play results saved.'));
    }

    public function cancelEdit(): void
    {
        $this->reset('editingPlayId', 'revision', 'showForm', 'gameId', 'gameName', 'playedAt', 'outcome', 'notes', 'players');
        $this->resetValidation();
        unset($this->playerNames, $this->gameChoices);
    }

    #[On('game-night-updated')]
    public function refreshPlays(): void
    {
        unset($this->gameNight, $this->plays);
    }
}; ?>

<flux:card class="space-y-5" wire:poll.30s="refreshPlays">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="lg" level="2">{{ __('Games played') }}</flux:heading>
            <flux:text>{{ __('Results belong to this date. The host can record plays after the event starts and correct them afterward.') }}</flux:text>
        </div>
        @can('logPlays', $this->gameNight)
            <flux:button wire:click="newPlay">{{ __('Log a play') }}</flux:button>
        @endcan
    </div>
    @if ($showForm)
        @can('logPlays', $this->gameNight)
            <form wire:submit="save" class="space-y-5 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading level="3">{{ $editingPlayId ? __('Correct play results') : __('Log a game played') }}</flux:heading>
                <flux:select wire:model.live="gameId" :label="__('Game')" variant="listbox" searchable>
                    <flux:select.option value="">{{ __('Enter a game name manually') }}</flux:select.option>
                    @foreach ($this->gameChoices as $game)
                        <flux:select.option :value="$game->id" wire:key="play-game-{{ $game->id }}">{{ $game->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                @if (! $gameId)
                    <flux:input wire:model="gameName" :label="__('Game name')" maxlength="255" required />
                @endif
                <flux:input wire:model="playedAt" type="datetime-local" :label="__('Played at (:timezone)', ['timezone' => $this->gameNight->timezone])" required />
                <flux:select wire:model.live="outcome" :label="__('Result type')">
                    @foreach (PlayOutcome::cases() as $result)
                        <flux:select.option :value="$result->value" wire:key="play-outcome-{{ $result->value }}">{{ $result->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:text>{{ __('Select who played from the host and confirmed attendees. Scores are optional and may be negative or have up to two decimal places.') }}</flux:text>
                @if ($outcome === 'competitive')
                    <flux:text>{{ __('Mark the winner explicitly using the game’s scoring rules. Mark every tied winner when applicable.') }}</flux:text>
                @else
                    <flux:text>{{ __('The cooperative result applies to every selected player.') }}</flux:text>
                @endif
                <flux:error name="players" />
                <flux:error name="players.*" />
                <div class="space-y-4">
                    @foreach ($players as $index => $row)
                        @php($playerName = $this->playerNames[$row['id'] ? 'participant-'.$row['id'] : 'user-'.$row['userId']] ?? __('Unavailable player'))
                        <div wire:key="play-player-{{ $editingPlayId ?? 'new' }}-{{ $index }}" class="space-y-3 rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800">
                            <flux:checkbox wire:model.live="players.{{ $index }}.selected" :label="$playerName" />
                            @if ($row['selected'])
                                <flux:input wire:model="players.{{ $index }}.score" type="number" step="0.01" :label="__(':name score (optional)', ['name' => $playerName])" />
                                @if ($outcome === 'competitive')
                                    <flux:checkbox wire:model="players.{{ $index }}.winner" :label="__(':name won or tied for the win', ['name' => $playerName])" />
                                @endif
                            @endif
                        </div>
                    @endforeach
                </div>
                <flux:textarea wire:model="notes" :label="__('Play notes (optional)')" rows="2" maxlength="2000" />
                <flux:error name="play" />
                <div class="flex flex-wrap gap-3">
                    <flux:button type="submit" variant="primary">{{ __('Save play results') }}</flux:button>
                    <flux:button type="button" wire:click="cancelEdit">{{ __('Discard changes') }}</flux:button>
                </div>
            </form>
        @endcan
    @endif
    @forelse ($this->plays as $play)
        <div wire:key="recorded-play-{{ $play->id }}-{{ $play->revision }}" class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading class="break-words">{{ $play->game_name }}</flux:heading>
                    <flux:text>{{ $play->played_at->setTimezone($this->gameNight->timezone)->format('M j, Y · g:i A T') }} · {{ $this->gameNight->timezone }}</flux:text>
                    <flux:badge size="sm">{{ $play->outcome->label() }}</flux:badge>
                </div>
                @if ($play->scorecard)
                    <flux:button :href="route('scorecards.show', $play->scorecard)" wire:navigate size="sm">{{ __('View scorecard') }}</flux:button>
                @else
                @can('logPlays', $this->gameNight)
                    <flux:button size="sm" wire:click="edit({{ $play->id }})" aria-label="{{ __('Correct results for :game', ['game' => $play->game_name]) }}">{{ __('Correct results') }}</flux:button>
                @endcan
                @endif
            </div>
            @foreach ($play->participants as $participant)
                <div wire:key="recorded-player-{{ $participant->id }}" class="flex flex-wrap items-center gap-2">
                    <flux:text class="break-words">{{ $participant->user?->name ?? __('Deleted player') }} · {{ $participant->score === null ? __('No score recorded') : __('Score: :score', ['score' => $participant->score]) }}</flux:text>
                    @if ($play->outcome === PlayOutcome::Competitive && $participant->is_winner)
                        <flux:badge color="green" size="sm">{{ $play->participants->where('is_winner', true)->count() > 1 ? __('Tied winner') : __('Winner') }}</flux:badge>
                    @endif
                </div>
            @endforeach
            @if ($play->notes)
                <flux:text class="whitespace-pre-line break-words">{{ $play->notes }}</flux:text>
            @endif
        </div>
    @empty
        <flux:text>{{ __('No plays logged for this game night yet.') }}</flux:text>
    @endforelse
    @if ($this->plays->getCollection()->contains(fn ($play) => $play->game_id !== null))
        <x-bgg-attribution />
    @endif
    <flux:pagination :paginator="$this->plays" />
</flux:card>
