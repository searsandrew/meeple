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
            ->select(['id', 'user_id', 'name', 'game_name', 'published_at'])->with('author:id,name')->withAvg('ratings', 'rating')->withCount('ratings')
            ->orderBy('game_name')->orderBy('name')->orderBy('id')->paginate(18);
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <div class="flex flex-wrap items-center justify-between gap-4"><flux:heading size="xl" level="1">{{ __('Scorecard directory') }}</flux:heading><flux:button :href="route('scorecard-designs.create')" wire:navigate variant="primary">{{ __('Create a design') }}</flux:button></div>
    <flux:text>{{ __('Find a design for your game, use it at a game night, or copy it to create your own version. Designs are made by players; check the edition and try the rules before playing.') }}</flux:text>
    <div class="grid gap-4 sm:grid-cols-2"><flux:input wire:model.live.debounce.300ms="search" :label="__('Search game or design')" maxlength="150" /><flux:select wire:model.live="filter" :label="__('Show')"><flux:select.option value="published">{{ __('Shared directory') }}</flux:select.option><flux:select.option value="mine">{{ __('My designs and drafts') }}</flux:select.option></flux:select></div>
    <div class="grid gap-4 sm:grid-cols-2">
        @forelse ($this->designs as $design)
            <flux:card wire:key="directory-design-{{ $design->id }}" class="space-y-2">
                <flux:heading class="break-words"><flux:link :href="route('scorecard-designs.show', $design)" wire:navigate>{{ $design->name }}</flux:link></flux:heading>
                <flux:text class="break-words">{{ $design->game_name }} · {{ __('By :author', ['author' => $design->author?->name ?? __('Deleted account')]) }}</flux:text>
                <flux:badge size="sm">{{ $design->published_at ? __('Published') : __('Private draft') }}</flux:badge>
                <flux:text>{{ $design->ratings_count ? __(':average / 5 (:count ratings)', ['average' => number_format((float) $design->ratings_avg_rating, 1), 'count' => $design->ratings_count]) : __('No ratings yet') }}</flux:text>
            </flux:card>
        @empty
            <flux:text>{{ __('No designs found. Create the first one for your game.') }}</flux:text>
        @endforelse
    </div>
    {{ $this->designs->links() }}
</section>
