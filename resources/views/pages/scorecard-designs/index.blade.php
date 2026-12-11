<?php

use App\Models\ScorecardTemplate;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Scorecard directory')] class extends Component {
    use WithPagination;

    public string $search = '';
    public string $filter = 'published';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function designs(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $search = mb_substr(trim($this->search), 0, 150);

        return ScorecardTemplate::query()->when($this->filter === 'mine', fn ($query) => $query->where('user_id', Auth::id()), fn ($query) => $query->whereNotNull('published_at'))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('game_name', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%')))
            ->select(['id', 'user_id', 'name', 'game_name', 'published_at', 'group_id', 'description', 'definition'])->with('author:id,name')->withAvg('ratings', 'rating')->withCount(['ratings', 'comments'])
            ->orderBy('game_name')->orderBy('name')->orderBy('id')->paginate(18);
    }
}; ?>

<section class="flex min-w-0 flex-col gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-2xl"><p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('MADE BY PLAYERS. READY FOR YOUR TABLE.') }}</p><flux:heading size="xl" level="1" class="mt-2">{{ __('Scorecard directory') }}</flux:heading><flux:text class="mt-2">{{ __('Find a sheet for your game, check the rules, or copy a design and make it your own.') }}</flux:text></div>
        <flux:button :href="route('scorecard-designs.create')" wire:navigate variant="primary" icon="plus" class="min-h-11">{{ __('Create a design') }}</flux:button>
    </div>
    <flux:card class="space-y-4 rounded-2xl!">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="w-full sm:max-w-md"><flux:input wire:model.live.debounce.300ms="search" type="search" icon="magnifying-glass" :label="__('Search game or design')" placeholder="{{ __('Game, edition, or design name…') }}" maxlength="150" /></div>
            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Show designs') }}">
                <flux:button wire:click="$set('filter', 'published')" :variant="$filter !== 'mine' ? 'primary' : 'outline'" :aria-pressed="$filter !== 'mine' ? 'true' : 'false'" class="min-h-11">{{ __('Shared directory') }}</flux:button>
                <flux:button wire:click="$set('filter', 'mine')" :variant="$filter === 'mine' ? 'primary' : 'outline'" :aria-pressed="$filter === 'mine' ? 'true' : 'false'" class="min-h-11">{{ __('My designs and drafts') }}</flux:button>
            </div>
        </div>
        <flux:text size="sm">{{ $filter === 'mine' ? __('Your published designs, group sheets, and private drafts. Open a design to edit it or choose where to share it.') : __('Community designs may use different editions or house rules. Review the notes and try sample scoring before playing.') }}</flux:text>
    </flux:card>
    <div class="flex flex-wrap items-center justify-between gap-3" aria-live="polite"><flux:heading size="lg" level="2">{{ $filter === 'mine' ? __('Your designs') : __('Explore shared designs') }}</flux:heading><flux:text size="sm">{{ trans_choice(':count design|:count designs', $this->designs->total()) }}</flux:text></div>
    <p wire:loading.delay wire:target="search,filter" role="status" class="text-sm text-accent-content">{{ __('Finding scorecard designs…') }}</p>
    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        @forelse ($this->designs as $design)
            <article wire:key="directory-design-{{ $design->id }}" class="flex min-w-0 flex-col gap-4 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="flex items-start justify-between gap-3"><span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200"><flux:icon.squares-2x2 class="size-5" /></span><flux:badge size="sm" :color="$design->published_at ? 'teal' : 'zinc'">{{ $design->published_at ? __('Published') : ($design->group_id ? __('Group design') : __('Private draft')) }}</flux:badge></div>
                <div class="min-w-0 space-y-2"><p class="break-words text-xs font-semibold text-accent-content">{{ $design->game_name }}</p><flux:heading size="lg" level="3" class="break-words"><flux:link :href="route('scorecard-designs.show', $design)" wire:navigate class="text-zinc-900! no-underline! hover:underline! dark:text-white!">{{ $design->name }}</flux:link></flux:heading><flux:text size="sm" class="break-words">{{ __('By :author', ['author' => $design->author?->name ?? __('Deleted account')]) }}</flux:text>
                    @if ($design->description)<flux:text size="sm" class="line-clamp-3 break-words">{{ $design->description }}</flux:text>@endif
                </div>
                <div class="flex flex-wrap gap-2"><flux:badge size="sm">{{ trans_choice(':count category|:count categories', count($design->definition['categories'])) }}</flux:badge><flux:badge size="sm">{{ $design->definition['direction'] === 'highest' ? __('Highest wins') : __('Lowest wins') }}</flux:badge></div>
                <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-zinc-500 dark:text-zinc-400">
                    @foreach (array_unique(array_column($design->definition['rules'] ?? [['type' => 'points']], 'type')) as $type)
                        <span wire:key="directory-rule-{{ $design->id }}-{{ $type }}">{{ match ($type) { 'points' => __('Direct points'), 'count' => __('Item counts'), 'threshold' => __('Thresholds'), 'sets' => __('Matching sets'), default => __('Custom rules') } }}</span>
                    @endforeach
                </div>
                <div class="mt-auto space-y-4 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-zinc-600 dark:text-zinc-400"><p>{{ $design->ratings_count ? __(':average / 5 (:count ratings)', ['average' => number_format((float) $design->ratings_avg_rating, 1), 'count' => $design->ratings_count]) : __('No ratings yet') }}</p><p>{{ trans_choice(':count comment|:count comments', $design->comments_count) }}</p></div>
                    <flux:button :href="route('scorecard-designs.show', $design)" wire:navigate icon-trailing="arrow-right" class="min-h-11 w-full">{{ __('View design & rules') }}</flux:button>
                </div>
            </article>
        @empty
            <flux:card class="flex flex-col items-center gap-4 rounded-2xl! py-10! text-center md:col-span-2 xl:col-span-3"><span class="rounded-2xl bg-amber-100 p-4 text-amber-900 dark:bg-amber-950 dark:text-amber-200"><flux:icon.squares-2x2 class="size-8" /></span><flux:heading size="lg">{{ __('No designs found.') }}</flux:heading><flux:text class="max-w-md">{{ $search !== '' ? __('Try a different game or edition name, or create a sheet for your table.') : __('Create the first one for your game. You can keep it private or share it with other players.') }}</flux:text><div class="flex flex-wrap justify-center gap-2">@if ($search !== '')<flux:button wire:click="$set('search', '')" class="min-h-11">{{ __('Clear search') }}</flux:button>@endif<flux:button :href="route('scorecard-designs.create')" wire:navigate variant="primary" class="min-h-11">{{ __('Create a design') }}</flux:button></div></flux:card>
        @endforelse
    </div>
    <flux:pagination :paginator="$this->designs" />
</section>
