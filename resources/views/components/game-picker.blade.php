<?php

use App\Actions\BoardGameGeek;
use App\Models\Game;
use App\Models\GameNight;
use App\Models\Group;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Modelable;
use Livewire\Component;

/** @phpstan-import-type SearchResult from BoardGameGeek */
new class extends Component {
    /** @var list<int> */
    #[Modelable]
    public array $value = [];

    #[Locked]
    public int $groupId;

    #[Locked]
    public ?int $gameNightId = null;

    public string $bggSearch = '';

    /** @var list<SearchResult> */
    #[Locked]
    public array $results = [];

    #[Locked]
    public bool $searched = false;

    public function mount(int $groupId, ?int $gameNightId = null): void
    {
        $this->groupId = $groupId;
        $this->gameNightId = $gameNightId;
        $this->authorizeSelection();
    }

    /** @return Collection<int, Game> */
    #[Computed]
    public function selectedGames(): Collection
    {
        $this->authorizeSelection();
        $this->validateSelection();

        return Game::query()->whereIn('id', $this->value)->orderBy('name')->orderBy('id')->get();
    }

    public function search(BoardGameGeek $bgg): void
    {
        $this->authorizeSelection();
        $this->results = [];
        $this->searched = false;
        $this->bggSearch = trim($this->bggSearch);
        $this->validate(['bggSearch' => ['required', 'string', 'min:2', 'max:100']]);
        $this->limitRequests();
        $this->results = $bgg->search($this->bggSearch);
        $this->searched = true;
    }

    public function add(int $bggId, BoardGameGeek $bgg): void
    {
        $this->authorizeSelection();
        $this->validateSelection();
        if (! in_array($bggId, array_column($this->results, 'id'), true)) {
            throw ValidationException::withMessages(['bggSearch' => __('Search for the game before adding it.')]);
        }
        if (count($this->value) >= 20) {
            throw ValidationException::withMessages(['bggSearch' => __('Choose up to 20 BGG games for a game night.')]);
        }
        $this->limitRequests();
        $game = $bgg->import($bggId);
        $this->value = array_values(array_unique([...$this->value, $game->id]));
        $this->resetValidation('bggSearch');
        unset($this->selectedGames);
    }

    public function remove(int $gameId): void
    {
        $this->authorizeSelection();
        $this->value = array_values(array_filter($this->value, fn ($id) => (int) $id !== $gameId));
        unset($this->selectedGames);
    }

    private function authorizeSelection(): void
    {
        if ($this->gameNightId !== null) {
            $this->authorize('update', GameNight::query()->findOrFail($this->gameNightId));
        } else {
            $this->authorize('create', [GameNight::class, Group::query()->findOrFail($this->groupId)]);
        }
    }

    private function validateSelection(): void
    {
        $this->validate(['value' => ['array', 'max:20'], 'value.*' => ['integer', 'distinct']]);
    }

    private function limitRequests(): void
    {
        $key = 'bgg:users:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw ValidationException::withMessages(['bggSearch' => __('Please wait a minute before searching for more games.')]);
        }
        RateLimiter::hit($key, 60);
    }
}; ?>

<div class="space-y-4">
    <div>
        <flux:heading>{{ __('Games from BoardGameGeek (optional)') }}</flux:heading>
        <flux:text>{{ __('Search for a game, then add it to this schedule. You can change games for individual dates later.') }}</flux:text>
    </div>
    @if (filled(config('services.bgg.token')))
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <flux:input wire:model="bggSearch" wire:keydown.enter.prevent="search" :label="__('Search BoardGameGeek')" placeholder="{{ __('e.g. Cascadia') }}" maxlength="100" class="min-w-0 flex-1" />
            <flux:button type="button" wire:click="search" wire:loading.attr="disabled" wire:target="search,add">{{ __('Search games') }}</flux:button>
        </div>
    @else
        <flux:text>{{ __('BoardGameGeek search is unavailable right now. You can enter game names manually below.') }}</flux:text>
    @endif
    @if (filled(config('services.bgg.token')) || $this->selectedGames->isNotEmpty())
        <x-bgg-attribution />
    @endif
    <flux:error name="bggSearch" />
    <flux:text wire:loading wire:target="search,add">{{ __('Contacting BoardGameGeek…') }}</flux:text>
    @if ($searched)
        @if ($results === [])
            <flux:text>{{ __('No games found. Try another name or enter the game manually below.') }}</flux:text>
        @else
            <div class="max-h-72 space-y-2 overflow-y-auto rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                @foreach ($results as $result)
                    <div wire:key="bgg-result-{{ $result['id'] }}" class="flex items-center justify-between gap-3">
                        <flux:text class="min-w-0 break-words">{{ $result['name'] }} @if ($result['year']) ({{ $result['year'] }}) @endif</flux:text>
                        @if ($this->selectedGames->contains('bgg_id', $result['id']))
                            <flux:badge>{{ __('Added') }}</flux:badge>
                        @else
                            <flux:button type="button" size="sm" wire:click="add({{ $result['id'] }})" wire:loading.attr="disabled" wire:target="search,add" aria-label="{{ __('Add :game', ['game' => $result['name']]) }}">{{ __('Add') }}</flux:button>
                        @endif
                    </div>
                @endforeach
            </div>
            <flux:text>{{ __('Showing up to 20 matches. Refine your search if the game is missing.') }}</flux:text>
        @endif
    @endif
    @if ($this->selectedGames->isNotEmpty())
        <div class="space-y-3">
            <flux:heading size="sm">{{ __('Selected BGG games') }}</flux:heading>
            @foreach ($this->selectedGames as $game)
                <div wire:key="selected-game-{{ $game->id }}" class="flex items-center justify-between gap-3">
                    <flux:text class="min-w-0 break-words">{{ $game->name }} @if ($game->year_published) ({{ $game->year_published }}) @endif</flux:text>
                    <flux:button type="button" size="sm" wire:click="remove({{ $game->id }})" aria-label="{{ __('Remove :game', ['game' => $game->name]) }}">{{ __('Remove') }}</flux:button>
                </div>
            @endforeach
        </div>
    @endif
</div>
