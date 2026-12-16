<?php

use App\Actions\BrowseScorecardDirectory;
use App\Models\ScorecardTemplate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Query\JoinClause;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Scorecard directory')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';
    #[Url]
    public string $filter = 'published';

    public function updatedSearch(): void { $this->resetPage(); }
    public function updatedFilter(): void { $this->resetPage(); }

    /** @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, ScorecardTemplate> */
    #[Computed]
    public function games(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return app(BrowseScorecardDirectory::class)->query(Auth::user(), $this->filter, $this->search)
            ->leftJoin('games as cover_games', fn (JoinClause $join) => $join->on('cover_games.id', '=', 'scorecard_templates.game_id')->whereNotNull('cover_games.bgg_id'))
            ->selectRaw('MIN(scorecard_templates.id) as id, scorecard_templates.game_key, MIN(scorecard_templates.game_name) as game_name, MIN(cover_games.id) as game_id, COUNT(*) as variant_count')
            ->groupBy('scorecard_templates.game_key')->with('game')->orderBy('game_name')->paginate(12);
    }
}; ?>

<section class="flex min-w-0 flex-col gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-2xl"><p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('FIND YOUR GAME. PICK YOUR RULES.') }}</p><flux:heading size="xl" level="1" class="mt-2">{{ __('Scorecard directory') }}</flux:heading><flux:text class="mt-2">{{ __('Start with your game, then compare editions, expansions, and house rules in one place.') }}</flux:text></div>
        <flux:button :href="route('scorecard-designs.create')" wire:navigate variant="primary" icon="plus" class="min-h-11">{{ __('Create a design') }}</flux:button>
    </div>
    <flux:card class="space-y-4 rounded-2xl!">
        <flux:input wire:model.live.debounce.300ms="search" type="search" icon="magnifying-glass" :label="__('Search game or variant')" placeholder="{{ __('7 Wonders, Wingspan, base game…') }}" maxlength="150" />
        <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Show designs') }}">
            @foreach (['published' => __('Shared directory'), 'mine' => __('My designs and drafts'), 'hidden' => __('Hidden designs')] as $value => $label)
                <flux:button wire:click="$set('filter', '{{ $value }}')" :variant="$filter === $value ? 'primary' : 'outline'" :aria-pressed="$filter === $value ? 'true' : 'false'" class="min-h-11" wire:key="directory-filter-{{ $value }}">{{ $label }}</flux:button>
            @endforeach
        </div>
        <flux:text size="sm">{{ $filter === 'hidden' ? __('Hidden only for you. Open a game to restore any design.') : __('One entry per game. Open it to compare variants, authors, ratings, and comments.') }}</flux:text>
    </flux:card>
    <div class="flex flex-wrap items-center justify-between gap-3"><flux:heading size="lg" level="2">{{ $filter === 'mine' ? __('Your games and designs') : ($filter === 'hidden' ? __('Games with hidden designs') : __('Explore games')) }}</flux:heading><flux:text size="sm" role="status">{{ trans_choice(':count game|:count games', $this->games->total()) }}</flux:text></div>
    <flux:text wire:loading.delay wire:target="search,filter" role="status">{{ __('Finding games…') }}</flux:text>
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @forelse ($this->games as $game)
            <article wire:key="directory-game-{{ $game->game_key }}" class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <x-game-box-art :name="$game->game_name" :src="$game->game?->thumbnail_url" class="aspect-[4/3]! rounded-none!" />
                <div class="flex flex-1 flex-col gap-3 p-5"><flux:heading size="lg" level="3" class="break-words">{{ $game->game_name }}</flux:heading><flux:text>{{ trans_choice(':count variant|:count variants', (int) $game->getAttribute('variant_count')) }}</flux:text>
                    <flux:button :href="route('scorecard-designs.game', ['gameKey' => $game->game_key, 'filter' => $filter, 'search' => $search])" wire:navigate icon-trailing="arrow-right" class="mt-auto min-h-11 w-full" :aria-label="__('Compare variants for :game', ['game' => $game->game_name])">{{ $filter === 'hidden' ? __('Review hidden designs') : __('Compare variants') }}</flux:button>
                </div>
            </article>
        @empty
            <flux:card class="space-y-4 py-10! text-center sm:col-span-2 xl:col-span-3"><flux:heading size="lg" level="3">{{ __('No designs found.') }}</flux:heading><flux:text>{{ $filter === 'hidden' ? __('You have no hidden designs matching this search.') : __('Try another game or variant name, or create a design for your table.') }}</flux:text><flux:button :href="route('scorecard-designs.create')" wire:navigate variant="primary">{{ __('Choose a game') }}</flux:button></flux:card>
        @endforelse
    </div>
    <flux:pagination :paginator="$this->games" />
    @if ($this->games->getCollection()->contains(fn ($game) => $game->game?->bgg_id !== null))<x-bgg-attribution />@endif
</section>
