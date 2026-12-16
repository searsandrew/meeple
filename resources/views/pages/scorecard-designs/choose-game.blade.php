<?php

use App\Actions\BoardGameGeek;
use App\Models\Game;
use App\Models\ScorecardTemplate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** @phpstan-import-type SearchResult from BoardGameGeek */
new #[Title('Choose a game for your scorecard')] class extends Component {
    public string $search = '';
    #[Locked]
    public ?int $selectedGameId = null;
    #[Locked]
    public string $selectedName = '';
    /** @var list<SearchResult> */
    #[Locked]
    public array $bggResults = [];
    #[Locked]
    public bool $bggSearched = false;

    public function updatedSearch(): void
    {
        $this->reset('bggResults', 'bggSearched', 'selectedGameId', 'selectedName');
        $this->resetValidation();
        unset($this->existingDesigns, $this->existingCount, $this->selectedGame, $this->games);
    }

    /** @return Collection<int, Game> */
    #[Computed]
    public function games(): Collection
    {
        $search = mb_substr(trim($this->search), 0, 150);
        return Game::query()->availableTo(Auth::user())->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')->orderBy('id')->limit(12)->get();
    }

    public function chooseGame(int $id): void
    {
        $game = Game::query()->availableTo(Auth::user())->findOrFail($id);
        $this->selectedGameId = $game->id;
        $this->selectedName = $game->name;
        unset($this->existingDesigns, $this->existingCount, $this->selectedGame, $this->games);
    }

    public function chooseManual(): void
    {
        $this->search = Str::squish($this->search);
        $this->validate(['search' => ['required', 'string', 'max:150']]);
        $this->selectedGameId = null;
        $this->selectedName = $this->search;
        unset($this->existingDesigns, $this->existingCount, $this->selectedGame, $this->games);
    }

    public function searchBgg(BoardGameGeek $bgg): void
    {
        $this->resetValidation('bgg');
        $this->validate(['search' => ['required', 'string', 'min:2', 'max:150']]);
        $key = 'scorecard-game-search:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['bgg' => __('Please wait a minute before searching BGG again.')]);
        }
        RateLimiter::hit($key, 60);
        try {
            $this->bggResults = $bgg->search($this->search);
            $this->bggSearched = true;
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['bgg' => $exception->validator->errors()->first()]);
        }
    }

    public function chooseBgg(int $id, BoardGameGeek $bgg): void
    {
        abort_unless(collect($this->bggResults)->contains('id', $id), 404);
        try {
            $game = $bgg->import($id);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['bgg' => $exception->validator->errors()->first()]);
        }
        $this->chooseGame($game->id);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<ScorecardTemplate> */
    private function matchingDesigns(): \Illuminate\Database\Eloquent\Builder
    {
        return ScorecardTemplate::query()->viewableBy(Auth::user())->where('game_key', ScorecardTemplate::gameKey($this->selectedName))
            ->whereDoesntHave('hiddenBy', fn ($query) => $query->where('users.id', Auth::id()));
    }

    #[Computed]
    public function existingCount(): int { return $this->selectedName === '' ? 0 : $this->matchingDesigns()->count(); }

    /** @return Collection<int, ScorecardTemplate> */
    #[Computed]
    public function existingDesigns(): Collection
    {
        return $this->selectedName === '' ? new Collection : $this->matchingDesigns()->with('author:id,name')->orderBy('name')->limit(6)->get();
    }

    #[Computed]
    public function selectedGame(): ?Game
    {
        return $this->selectedGameId === null ? null : Game::query()->availableTo(Auth::user())->find($this->selectedGameId);
    }
}; ?>

<section class="mx-auto flex w-full min-w-0 max-w-5xl flex-col gap-6">
    <flux:link :href="route('scorecard-designs.index')" wire:navigate class="self-start">{{ __('← Scorecard directory') }}</flux:link>
    <div><p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('START WITH YOUR GAME') }}</p><flux:heading size="xl" level="1" class="mt-2">{{ __('Which game are you scoring?') }}</flux:heading><flux:text class="mt-2">{{ __('Choose a game to see existing scorecards before you build. You can use one, copy and customize, or create your own variant.') }}</flux:text></div>
    <flux:card class="space-y-4 rounded-2xl!">
        <flux:input wire:model.live.debounce.300ms="search" type="search" :label="__('Game name')" placeholder="{{ __('Search your games and the saved catalog…') }}" maxlength="150" icon="magnifying-glass" />
        <div class="flex flex-wrap gap-2"><flux:button wire:click="searchBgg" :disabled="mb_strlen(trim($search)) < 2">{{ __('Search BGG') }}</flux:button><flux:button wire:click="chooseManual" :disabled="trim($search) === ''">{{ __('Use this name without BGG') }}</flux:button></div>
        <flux:text size="sm">{{ __('The saved catalog uses local game data. BGG is searched only when you press Search BGG. You don’t need a BGG account.') }}</flux:text><flux:error name="bgg" /><flux:error name="search" />
        <flux:text wire:loading wire:target="searchBgg,chooseBgg" role="status">{{ __('Checking BGG…') }}</flux:text>
    </flux:card>
    @if ($selectedName !== '')
        <flux:card class="space-y-5 rounded-2xl! border-t-4! border-t-teal-600!" wire:key="selected-game-{{ $selectedName }}">
            <div class="flex items-center gap-4"><x-game-box-art :name="$selectedName" :src="$this->selectedGame?->thumbnail_url" class="size-24 shrink-0" /><div class="min-w-0"><flux:heading size="lg" level="2" class="break-words">{{ $selectedName }}</flux:heading><flux:text class="mt-2" role="status">{{ $this->existingCount ? trans_choice(':count existing design to consider|:count existing designs to consider', $this->existingCount) : __('No visible designs yet. Yours can be the first.') }}</flux:text></div></div>
            @if ($this->existingCount)
                <div class="divide-y divide-zinc-100 dark:divide-zinc-800">@foreach ($this->existingDesigns as $design)<div wire:key="existing-design-{{ $design->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3"><div class="min-w-0"><flux:heading level="3" class="break-words">{{ $design->name }}</flux:heading><flux:text size="sm">{{ __('By :author', ['author' => $design->author?->name ?? __('Deleted account')]) }}</flux:text></div><flux:button :href="route('scorecard-designs.show', $design)" wire:navigate>{{ __('View or copy') }}</flux:button></div>@endforeach</div>
                <flux:link :href="route('scorecard-designs.game', ['gameKey' => \App\Models\ScorecardTemplate::gameKey($selectedName)])" wire:navigate>{{ __('Compare variants and ratings') }}</flux:link>
            @endif
            <flux:button :href="route('scorecard-designs.build', ['game' => $selectedGameId, 'gameName' => $selectedName])" wire:navigate variant="primary" class="min-h-11 w-full sm:w-auto">{{ __('Create my own variant') }}</flux:button>
        </flux:card>
    @endif
    @if ($bggSearched)
        <section class="space-y-3" aria-label="{{ __('BGG search results') }}"><flux:heading level="2">{{ __('BGG matches') }}</flux:heading>@forelse ($bggResults as $result)<flux:card wire:key="bgg-game-{{ $result['id'] }}" class="flex flex-wrap items-center justify-between gap-3"><div class="min-w-0"><flux:heading class="break-words">{{ $result['name'] }}</flux:heading>@if ($result['year'])<flux:text size="sm">{{ $result['year'] }}</flux:text>@endif</div><flux:button wire:click="chooseBgg({{ $result['id'] }})" :aria-label="__('Choose :game from BGG', ['game' => $result['name']])">{{ __('Choose game') }}</flux:button></flux:card>@empty<flux:text>{{ __('No BGG matches found. You can still use the game name without BGG.') }}</flux:text>@endforelse</section>
    @endif
    <section class="space-y-3" aria-label="{{ __('Saved games') }}"><flux:heading size="lg" level="2">{{ $search === '' ? __('Games in your saved catalog') : __('Matching saved games') }}</flux:heading><div class="grid gap-3 sm:grid-cols-2 md:grid-cols-3">
        @forelse ($this->games as $game)<flux:card wire:key="choose-game-{{ $game->id }}" class="flex min-w-0 flex-col gap-3 rounded-2xl!"><x-game-box-art :name="$game->name" :src="$game->thumbnail_url" class="mx-auto w-full max-w-40" /><flux:heading level="3" class="break-words">{{ $game->name }}</flux:heading>@if ($game->year_published)<flux:text size="sm">{{ $game->year_published }}</flux:text>@endif<flux:button wire:click="chooseGame({{ $game->id }})" class="mt-auto w-full" :aria-label="__('Choose :game', ['game' => $game->name])">{{ __('Choose game') }}</flux:button></flux:card>@empty<flux:text class="sm:col-span-2">{{ __('No matching saved games. Search BGG or use a game name above.') }}</flux:text>@endforelse
    </div></section>
    <x-bgg-attribution />
</section>
