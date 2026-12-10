<?php

use App\Actions\BoardGameGeek;
use App\Actions\ManageBggCollection;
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

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6" @if ($this->user->collectionImportInProgress()) wire:poll.5s="checkImport" @endif>
    <div>
        <flux:heading size="xl" level="1">{{ __('My collection') }}</flux:heading>
        <flux:text class="mt-2">{{ __('Import the games you own on BoardGameGeek, then choose from them when planning a game night. Your collection is only visible to you.') }}</flux:text>
    </div>
    <flux:card class="space-y-5">
        <form wire:submit="saveUsername" class="space-y-4">
            <flux:input wire:model="bggUsername" :label="__('BGG username')" :description="__('Use a public BGG username, not a profile URL. Changing or clearing it removes the imported collection from your account; games already selected for events stay in place.')" maxlength="100" />
            <flux:button type="submit">{{ __('Save username') }}</flux:button>
        </form>
        <flux:separator />
        @if ($this->user->bgg_username)
            <flux:text>{{ __('Saved BGG username: :username', ['username' => $this->user->bgg_username]) }}</flux:text>
        @endif
        @if ($this->user->bgg_collection_synced_at)
            <flux:text>{{ __('Last successful import: :time', ['time' => $this->user->bgg_collection_synced_at->utc()->format('M j, Y · g:i A').' UTC']) }}</flux:text>
        @endif
        @if ($this->user->collectionImportInProgress())
            <flux:callout>
                <flux:callout.heading>{{ __('Import in progress') }}</flux:callout.heading>
                <flux:callout.text>{{ $this->user->bgg_collection_error ?? __('Your import is queued. This page will update automatically when it finishes.') }}</flux:callout.text>
            </flux:callout>
        @elseif ($this->user->bgg_collection_status === BggCollectionStatus::Failed)
            <flux:callout color="amber"><flux:callout.text>{{ $this->user->bgg_collection_error }}</flux:callout.text></flux:callout>
        @elseif (in_array($this->user->bgg_collection_status, [BggCollectionStatus::Queued, BggCollectionStatus::Waiting], true))
            <flux:callout color="amber"><flux:callout.text>{{ __('This import has not finished. Try refreshing your collection again.') }}</flux:callout.text></flux:callout>
        @elseif ($this->user->bgg_collection_status === BggCollectionStatus::Ready)
            <flux:text>{{ __('Collection is up to date with your last import.') }}</flux:text>
        @endif
        @if (filled(config('services.bgg.token')))
            <flux:button wire:click="refreshCollection" variant="primary" :disabled="$this->user->collectionImportInProgress() || ! $this->user->bgg_username">{{ $this->user->bgg_collection_synced_at ? __('Refresh collection') : __('Import owned games') }}</flux:button>
            <flux:text>{{ __('Only games marked as owned are imported, including expansions. BGG may take a few minutes to prepare an export. Temporary failures retry for up to 15 minutes; your last successful collection stays available during a refresh.') }}</flux:text>
        @else
            <flux:text>{{ __('BGG imports are unavailable right now. You can still browse a saved collection and enter games manually when planning an event.') }}</flux:text>
        @endif
        <flux:error name="collection" />
        <x-bgg-attribution />
    </flux:card>
    <flux:card class="space-y-4">
        <flux:heading size="lg" level="2">{{ __('Owned games') }}</flux:heading>
        <flux:input wire:model.live.debounce.300ms="collectionSearch" :label="__('Filter my collection')" maxlength="100" type="search" />
        @if ($this->games->isEmpty())
            <flux:text>{{ $collectionSearch !== '' ? __('No matching games in your collection.') : ($this->user->bgg_collection_status === BggCollectionStatus::Ready ? __('No games marked as owned were found in your last import.') : __('No games imported yet. Save your BGG username and import your owned games to get started.')) }}</flux:text>
        @else
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->games as $game)
                    <div wire:key="collection-game-{{ $game->id }}" class="flex items-start gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                        @if ($game->thumbnail_url)
                            <img src="{{ $game->thumbnail_url }}" alt="{{ __('Cover of :game', ['game' => $game->name]) }}" loading="lazy" referrerpolicy="no-referrer" class="h-16 w-16 shrink-0 rounded object-contain" />
                        @endif
                        <div class="min-w-0 space-y-1">
                            <flux:link :href="$game->bggUrl()" target="_blank" rel="noopener noreferrer" class="break-words">{{ $game->name }}</flux:link>
                            @if ($game->year_published)
                                <flux:text>{{ $game->year_published }}</flux:text>
                            @endif
                            @if ($game->min_players && $game->max_players)
                                <flux:text>{{ __(':min–:max players', ['min' => $game->min_players, 'max' => $game->max_players]) }}</flux:text>
                            @endif
                            @if ($game->playing_time)
                                <flux:text>{{ __('About :minutes minutes', ['minutes' => $game->playing_time]) }}</flux:text>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
        <flux:pagination :paginator="$this->games" />
    </flux:card>
</section>
