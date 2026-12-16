<?php

use App\Actions\BoardGameGeek;
use App\Actions\ManageGameLibrary;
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

    public string $gameName = '';

    public function addManualGame(ManageGameLibrary $library): void
    {
        $this->authorizeSelection();
        $this->validateSelection();
        if (count($this->value) >= 20) {
            throw ValidationException::withMessages(['gameName' => __('Choose up to 20 games for a game night.')]);
        }
        $game = $library->add(Auth::user(), $this->gameName);
        $this->value = array_values(array_unique([...$this->value, $game->id]));
        $this->reset('gameName');
        $this->resetValidation('gameName');
        unset($this->selectedGames, $this->collectionGames);
    }

    public string $bggSearch = '';
    public string $collectionSearch = '';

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

        return Game::query()->availableTo(Auth::user())->whereIn('id', $this->value)->orderBy('name')->orderBy('id')->get();
    }

    /** @return Collection<int, Game> */
    #[Computed]
    public function collectionGames(): Collection
    {
        $this->authorizeSelection();
        $search = mb_substr(trim($this->collectionSearch), 0, 100);

        return Auth::user()->collectionGames()->when($search !== '', fn ($query) => $query->where('games.name', 'like', '%'.$search.'%'))->limit(20)->get();
    }

    public function addFromCollection(int $gameId): void
    {
        $this->authorizeSelection();
        $this->validateSelection();
        $game = Auth::user()->collectionGames()->findOrFail($gameId);
        if (in_array($game->id, $this->value, true)) {
            return;
        }
        if (count($this->value) >= 20) {
            throw ValidationException::withMessages(['collectionSearch' => __('Choose up to 20 BGG games for a game night.')]);
        }
        $this->value = [...$this->value, $game->id];
        $this->resetValidation('collectionSearch');
        unset($this->selectedGames);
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

    /** @return list<int> */
    #[Computed]
    public function lockedGameIds(): array
    {
        return $this->gameNightId === null ? [] : app(\App\Actions\ManagePlannedGames::class)->lockedGameIds(GameNight::query()->findOrFail($this->gameNightId));
    }

    public function remove(int $gameId): void
    {
        $this->authorizeSelection();
        if (in_array($gameId, $this->lockedGameIds, true)) {
            throw ValidationException::withMessages(['value' => __('This game is already used by a score sheet or play record.')]);
        }
        $this->value = array_values(array_filter($this->value, fn ($id) => (int) $id !== $gameId));
        unset($this->selectedGames);
    }

    private function authorizeSelection(): void
    {
        if ($this->gameNightId !== null) {
            $this->authorize('editGames', GameNight::query()->findOrFail($this->gameNightId));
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

<div class="min-w-0 space-y-5 border-y border-zinc-200 py-5 dark:border-zinc-700" x-data="{ source: 'collection' }">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading level="2">{{ __('Games on the table') }}</flux:heading>
        <flux:badge size="sm" color="teal">{{ count($value) }} / 20 {{ __('selected') }}</flux:badge>
    </div>
    <flux:text size="sm">{{ __('Choose games now or decide later. Repeating or duplicating a night copies these games by default. The host can change games for an individual date before it starts.') }}</flux:text>
    <section aria-label="{{ __('Selected games') }}" aria-live="polite" class="space-y-3 rounded-xl bg-teal-50 p-3 dark:bg-teal-950">
        @forelse ($this->selectedGames as $game)
            <div wire:key="selected-game-{{ $game->id }}" class="flex items-center gap-3">
                <x-game-artwork :game="$game" compact class="w-14" />
                <div class="min-w-0 flex-1"><p class="break-words text-sm font-semibold">{{ $game->name }}</p>@if (in_array($game->id, $this->lockedGameIds, true))<flux:badge size="sm">{{ __('Used in scoring · locked') }}</flux:badge>@endif @if ($game->year_published)<p class="text-xs text-zinc-600 dark:text-zinc-400">{{ $game->year_published }}</p>@endif</div>
                <flux:button type="button" variant="ghost" icon="x-mark" wire:click="remove({{ $game->id }})" :disabled="in_array($game->id, $this->lockedGameIds, true)" :aria-label="__('Remove :game', ['game' => $game->name])" class="min-h-11 min-w-11 shrink-0" />
            </div>
        @empty
            <p class="text-sm text-teal-900 dark:text-teal-200">{{ __('No games selected yet. Browse your collection or search BGG below.') }}</p>
        @endforelse
    </section>
    <flux:error name="value" />
    <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Choose games from') }}">
        <flux:button type="button" class="min-h-11" x-on:click="source = 'collection'" x-bind:aria-pressed="source === 'collection'" x-bind:class="source === 'collection' ? 'bg-teal-50! text-teal-900! dark:bg-teal-950! dark:text-teal-200!' : ''">{{ __('From my collection') }}</flux:button>
        <flux:button type="button" class="min-h-11" x-on:click="source = 'bgg'" x-bind:aria-pressed="source === 'bgg'" x-bind:class="source === 'bgg' ? 'bg-teal-50! text-teal-900! dark:bg-teal-950! dark:text-teal-200!' : ''">{{ __('Search BGG') }}</flux:button>
    </div>
    <div x-show="source === 'collection'" class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2"><flux:heading level="3">{{ __('Your shelf') }}</flux:heading><flux:link :href="route('collection.index')" target="_blank" rel="noopener noreferrer">{{ __('Manage collection') }}</flux:link></div>
        <flux:input wire:model.live.debounce.300ms="collectionSearch" :label="__('Find an owned game')" maxlength="100" type="search" icon="magnifying-glass" />
        <flux:error name="collectionSearch" />
        @if ($this->collectionGames->isEmpty())
            <div class="space-y-3 rounded-xl bg-canvas p-4 dark:bg-zinc-800">
                <flux:text>{{ __('No owned games found. Import your collection or use BGG search and manual entry below.') }}</flux:text>
                <flux:button type="button" x-on:click="source = 'bgg'" class="min-h-11">{{ __('Search BGG instead') }}</flux:button>
            </div>
        @else
            <div class="max-h-96 space-y-2 overflow-y-auto rounded-xl border border-zinc-200 p-2 dark:border-zinc-700" role="region" aria-label="{{ __('Owned games to select') }}" tabindex="0">
                @foreach ($this->collectionGames as $ownedGame)
                    <div wire:key="owned-game-{{ $ownedGame->id }}" class="flex items-center gap-3 rounded-lg p-2">
                        <x-game-artwork :game="$ownedGame" compact class="w-14" />
                        <div class="min-w-0 flex-1"><p class="break-words text-sm font-medium">{{ $ownedGame->name }}</p>@if ($ownedGame->year_published)<p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $ownedGame->year_published }}</p>@endif</div>
                        @if ($this->selectedGames->contains('id', $ownedGame->id))
                            <flux:badge size="sm" color="teal">{{ __('Added') }}</flux:badge>
                        @else
                            <flux:button type="button" variant="ghost" icon="plus" wire:click="addFromCollection({{ $ownedGame->id }})" :aria-label="__('Select owned game :game', ['game' => $ownedGame->name])" class="min-h-11 min-w-11 shrink-0" />
                        @endif
                    </div>
                @endforeach
            </div>
            <flux:text size="sm">{{ __('Showing up to 20 owned games. Filter by name to find more.') }}</flux:text>
        @endif
    </div>
    <div x-show="source === 'bgg'" x-cloak class="space-y-4">
        <div><flux:heading level="3">{{ __('Games from BoardGameGeek (optional)') }}</flux:heading><flux:text size="sm" class="mt-2">{{ __('Search by title, then add a match. A search only runs when you press Search games.') }}</flux:text></div>
        @if (filled(config('services.bgg.token')))
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <flux:input wire:model="bggSearch" wire:keydown.enter.prevent="search" :label="__('Search BoardGameGeek')" placeholder="{{ __('e.g. Cascadia') }}" maxlength="100" class="min-w-0 flex-1" />
                <flux:button type="button" wire:click="search" variant="primary" wire:loading.attr="disabled" wire:target="search,add" class="min-h-11">{{ __('Search games') }}</flux:button>
            </div>
        @else
            <flux:text>{{ __('BoardGameGeek search is unavailable right now. You can enter game names manually below.') }}</flux:text>
        @endif
        <flux:error name="bggSearch" />
        <p wire:loading.delay wire:target="search,add" role="status" class="text-sm text-accent-content">{{ __('Contacting BoardGameGeek…') }}</p>
        @if ($searched)
            @if ($results === [])
                <div class="rounded-xl bg-canvas p-4 dark:bg-zinc-800"><flux:text>{{ __('No games found. Try another name or enter the game manually below.') }}</flux:text></div>
            @else
                <div class="max-h-96 space-y-2 overflow-y-auto rounded-xl border border-zinc-200 p-2 dark:border-zinc-700" role="region" aria-label="{{ __('BGG search results') }}" tabindex="0">
                    @foreach ($results as $result)
                        <div wire:key="bgg-result-{{ $result['id'] }}" class="flex items-center justify-between gap-3 rounded-lg p-2">
                            <div class="min-w-0"><p class="break-words text-sm font-medium">{{ $result['name'] }}</p><p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $result['year'] ?? __('Year unknown') }} · BGG #{{ $result['id'] }}</p></div>
                            @if ($this->selectedGames->contains('bgg_id', $result['id']))
                                <flux:badge size="sm" color="teal">{{ __('Added') }}</flux:badge>
                            @else
                                <flux:button type="button" variant="ghost" icon="plus" wire:click="add({{ $result['id'] }})" wire:loading.attr="disabled" wire:target="search,add" :aria-label="__('Add :game', ['game' => $result['name']])" class="min-h-11 min-w-11 shrink-0" />
                            @endif
                        </div>
                    @endforeach
                </div>
                <flux:text size="sm">{{ __('Showing up to 20 matches. Refine your search if the game is missing.') }}</flux:text>
            @endif
        @endif
    </div>
    <details>
        <summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium text-accent-content">{{ __('Add a game without BGG') }}</summary>
        <div class="space-y-3 pt-3"><flux:input wire:model="gameName" wire:keydown.enter.prevent="addManualGame" :label="__('Game name')" maxlength="255" /><flux:text size="sm">{{ __('This adds the game to your owned library and selects it for this event.') }}</flux:text><flux:button type="button" wire:click="addManualGame" class="min-h-11">{{ __('Add and select game') }}</flux:button></div>
    </details>
    <x-bgg-attribution />
</div>
