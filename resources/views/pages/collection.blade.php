<?php

use App\Actions\BoardGameGeek;
use App\Actions\ManageBggCollection;
use App\Actions\ManageGameLibrary;
use App\Models\BggCollectionStatus;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('My collection')] class extends Component {
    use WithPagination;

    public string $bggUsername = '';
    public string $collectionSearch = '';
    public string $gameName = '';

    public function addGame(ManageGameLibrary $library): void
    {
        $library->add($this->user, $this->gameName);
        $this->reset('gameName', 'collectionSearch');
        $this->resetValidation('gameName');
        $this->resetPage('collectionPage');
        unset($this->games);
        Flux::modal('add-owned-game')->close();
        Flux::toast(variant: 'success', text: __('Game added to your library.'));
    }

    public function mount(): void
    {
        $this->bggUsername = Auth::user()->bgg_username ?? '';
    }

    #[Computed]
    public function user(): User
    {
        return User::query()->findOrFail(Auth::id());
    }

    /** @return LengthAwarePaginator<int, \App\Models\Game> */
    #[Computed]
    public function games(): LengthAwarePaginator
    {
        $search = mb_substr(trim($this->collectionSearch), 0, 100);

        return $this->user->collectionGames()->when($search !== '', fn ($query) => $query->where('games.name', 'like', '%'.$search.'%'))->paginate(24, pageName: 'collectionPage');
    }

    public function updatedCollectionSearch(): void
    {
        $this->resetPage('collectionPage');
    }

    public function saveUsername(ManageBggCollection $collections): void
    {
        $collections->saveUsername($this->user, $this->bggUsername);
        $this->bggUsername = trim($this->bggUsername);
        unset($this->user, $this->games);
        $this->resetPage('collectionPage');
        Flux::toast(text: __('BGG username saved.'));
    }

    public function refreshCollection(ManageBggCollection $collections, BoardGameGeek $bgg): void
    {
        $collections->refresh($this->user, $bgg);
        unset($this->user, $this->games);
        Flux::toast(text: __('Collection import queued.'));
    }

    public function checkImport(): void
    {
        unset($this->user, $this->games);
    }
}; ?>

<section class="flex min-w-0 flex-col gap-6" @if ($this->user->collectionImportInProgress()) wire:poll.5s="checkImport" @endif>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-xl">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('GOOD GAMES, READY TO PLAY.') }}</p>
            <flux:heading size="xl" level="1" class="mt-2">{{ __('My collection') }}</flux:heading>
            <flux:text class="mt-2">{{ __('Your shelf, ready for game night. Add games yourself or import from BGG, then choose them when making plans.') }}</flux:text>
        </div>
        <div class="flex flex-wrap gap-2"><flux:modal.trigger name="add-owned-game"><flux:button variant="primary" icon="plus" class="min-h-11">{{ __('Add a game') }}</flux:button></flux:modal.trigger><flux:button :href="route('game-nights.index')" wire:navigate icon="calendar-days" class="min-h-11">{{ __('Find a game night') }}</flux:button></div>
    </div>
    <flux:card class="space-y-5 rounded-2xl! border-t-4! border-t-coral!">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0 space-y-2">
                <flux:heading size="lg" level="2">{{ __('Your BGG connection') }}</flux:heading>
                @if ($this->user->bgg_username)
                    <p class="break-words text-sm font-medium text-accent-content">{{ __('Saved BGG username: :username', ['username' => $this->user->bgg_username]) }}</p>
                @else
                    <flux:text>{{ __('Connect your public BGG collection to bring your games here.') }}</flux:text>
                @endif
                @if ($this->user->bgg_collection_synced_at)
                    <flux:text size="sm">{{ __('Last successful import: :time', ['time' => $this->user->bgg_collection_synced_at->utc()->format('M j, Y · g:i A').' UTC']) }}</flux:text>
                @endif
            </div>
            @if (filled(config('services.bgg.token')))
                <flux:button wire:click="refreshCollection" variant="primary" icon="arrow-path" class="min-h-11 shrink-0" :disabled="$this->user->collectionImportInProgress() || ! $this->user->bgg_username">{{ $this->user->collectionImportInProgress() ? __('Import in progress') : ($this->user->bgg_collection_synced_at ? __('Refresh collection') : __('Import owned games')) }}</flux:button>
            @endif
        </div>
        <div role="status" aria-live="polite">
            @if ($this->user->collectionImportInProgress())
                <flux:callout color="teal">
                    <flux:callout.heading><span class="flex items-center gap-2"><flux:icon.arrow-path class="size-4 motion-safe:animate-spin" />{{ $this->user->bgg_collection_status === BggCollectionStatus::Queued ? __('Waiting to start') : __('Import in progress') }}</span></flux:callout.heading>
                    <flux:callout.text>{{ $this->user->bgg_collection_error ?? ($this->user->bgg_collection_status === BggCollectionStatus::Processing ? __('Downloading and saving your collection…') : __('Your import is queued and has not started yet. This page will update automatically when it finishes.')) }}</flux:callout.text>
                    @if ($this->user->bgg_collection_status === BggCollectionStatus::Queued && $this->user->bgg_collection_requested_at?->lt(now()->subMinute()))
                        <flux:callout.text>{{ __('This is taking longer than expected. Background processing has not started. You can keep using your saved games while you wait.') }}</flux:callout.text>
                    @endif
                    <flux:callout.text>{{ __('Checking saved import status every five seconds. These checks do not send requests to BGG.') }}</flux:callout.text>
                </flux:callout>
            @elseif ($this->user->bgg_collection_status === BggCollectionStatus::Failed)
                <flux:callout color="amber"><flux:callout.heading>{{ __('Let’s try that import again') }}</flux:callout.heading><flux:callout.text>{{ $this->user->bgg_collection_error }}</flux:callout.text></flux:callout>
            @elseif (in_array($this->user->bgg_collection_status, [BggCollectionStatus::Queued, BggCollectionStatus::Processing, BggCollectionStatus::Waiting], true))
                <flux:callout color="amber"><flux:callout.text>{{ __('This import has not finished. Try refreshing your collection again.') }}</flux:callout.text></flux:callout>
            @elseif ($this->user->bgg_collection_status === BggCollectionStatus::Ready)
                <p class="text-sm text-accent-content">{{ __('Collection is up to date with your last import.') }}</p>
            @endif
        </div>
        <flux:error name="collection" />
        <flux:error name="bggUsername" />
        <details @if (!$this->user->bgg_username) open @endif>
            <summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium text-accent-content">{{ $this->user->bgg_username ? __('Change BGG username') : __('Set up your collection') }}</summary>
            <form wire:submit="saveUsername" class="space-y-4 pt-3">
                <flux:input wire:model="bggUsername" :label="__('BGG username')" :description="__('Use a public BGG username, not a profile URL. Changing or clearing it removes BGG imports from your account; games you added yourself and games already selected for events stay in place.')" maxlength="100" />
                <flux:button type="submit" class="min-h-11">{{ __('Save username') }}</flux:button>
            </form>
        </details>
        @if (!filled(config('services.bgg.token')))
            <flux:text>{{ __('BGG imports are unavailable right now. You can still browse a saved collection and enter games manually when planning an event.') }}</flux:text>
        @endif
        <details>
            <summary class="flex min-h-11 cursor-pointer items-center text-sm text-zinc-600 dark:text-zinc-400">{{ __('How imports work') }}</summary>
            <flux:text size="sm" class="pt-2">{{ __('Only games marked as owned are imported, including expansions. BGG may take a few minutes to prepare an export. Temporary failures retry for up to 15 minutes; your last successful collection stays available during a refresh. Results may be reused for up to an hour to keep requests low. Your imported collection is only visible to you.') }}</flux:text>
        </details>
    </flux:card>
    <section class="space-y-4" aria-labelledby="owned-games-heading">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div><flux:heading size="lg" level="2" id="owned-games-heading">{{ __('Owned games') }}</flux:heading><flux:text size="sm" class="mt-1">{{ trans_choice(':count game|:count games', $this->games->total()) }}{{ $collectionSearch !== '' ? ' · '.__('matching your search') : '' }}</flux:text></div>
            <div class="w-full sm:max-w-sm"><flux:input wire:model.live.debounce.300ms="collectionSearch" :label="__('Filter my collection')" placeholder="{{ __('Find something to play…') }}" maxlength="100" type="search" icon="magnifying-glass" /></div>
        </div>
        <p wire:loading.delay wire:target="collectionSearch" role="status" class="text-sm text-accent-content">{{ __('Finding your games…') }}</p>
        @if ($this->games->isEmpty())
            <flux:card class="flex flex-col items-center gap-4 rounded-2xl! py-10! text-center">
                <span class="rounded-2xl bg-amber-100 p-4 text-amber-900 dark:bg-amber-950 dark:text-amber-200"><flux:icon.squares-2x2 class="size-8" /></span>
                <flux:heading size="lg">{{ $collectionSearch !== '' ? __('No matching games in your collection.') : __('Make room for your games') }}</flux:heading>
                <flux:text class="max-w-md">{{ $collectionSearch !== '' ? __('Try a different title or clear your search to see the whole shelf.') : ($this->user->bgg_collection_status === BggCollectionStatus::Ready ? __('No games marked as owned were found in your last import.') : __('No games saved yet. Add a game above, or connect BGG to import your owned games.')) }}</flux:text>
                @if ($collectionSearch !== '')<flux:button wire:click="$set('collectionSearch', '')" class="min-h-11">{{ __('Clear search') }}</flux:button>@endif
            </flux:card>
        @else
            <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4">
                @foreach ($this->games as $game)
                    <article wire:key="collection-game-{{ $game->id }}" class="min-w-0 space-y-4 rounded-2xl border border-zinc-200 bg-white p-3 sm:p-4 dark:border-zinc-700 dark:bg-zinc-900">
                        <x-game-artwork :game="$game" />
                        <div class="space-y-2">
                            <flux:heading level="3" class="break-words">@if ($game->bgg_id)<flux:link :href="$game->bggUrl()" target="_blank" rel="noopener noreferrer" class="text-zinc-900! no-underline! hover:underline! dark:text-white!">{{ $game->name }}</flux:link>@else{{ $game->name }}@endif</flux:heading>
                            @if (!$game->bgg_id)<flux:badge size="sm">{{ __('Added by you') }}</flux:badge>@endif
                            @if ($game->year_published)<p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $game->year_published }}</p>@endif
                            <div class="flex flex-wrap gap-2">
                                @if ($game->min_players && $game->max_players)<flux:badge size="sm" color="teal">{{ __(':min–:max players', ['min' => $game->min_players, 'max' => $game->max_players]) }}</flux:badge>@endif
                                @if ($game->playing_time)<flux:badge size="sm" color="amber">{{ __(':minutes min', ['minutes' => $game->playing_time]) }}</flux:badge>@endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
        <flux:pagination :paginator="$this->games" />
        <x-bgg-attribution />
    </section>
    <flux:modal name="add-owned-game" class="w-full max-w-lg! min-w-0! space-y-5">
        <div><flux:heading size="lg" level="2">{{ __('Add a game to your library') }}</flux:heading><flux:text class="mt-2">{{ __('No BGG account needed. Your game stays in your library when you refresh or disconnect BGG.') }}</flux:text></div>
        <form wire:submit="addGame" class="space-y-4"><flux:input wire:model="gameName" :label="__('Game name')" maxlength="255" required /><flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Add owned game') }}</flux:button></form>
    </flux:modal>
</section>
