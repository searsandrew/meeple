<?php

use App\Actions\BrowseScorecardDirectory;
use App\Actions\ManageScorecardDesigns;
use App\Models\ScorecardTemplate;
use Illuminate\Support\Facades\Auth;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Scorecard variants')] class extends Component {
    use WithPagination;
    #[Locked]
    public string $gameKey;
    #[Url]
    public string $filter = 'published';
    #[Url]
    public string $search = '';
    #[Locked]
    public string $feedback = '';

    public function mount(string $gameKey): void
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $gameKey), 404);
        $this->gameKey = $gameKey;
        $this->gameDesign;
    }

    #[Computed]
    public function gameDesign(): ScorecardTemplate
    {
        return ScorecardTemplate::query()->viewableBy(Auth::user())->where('game_key', $this->gameKey)->with('game')->orderBy('id')->firstOrFail();
    }

    /** @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, ScorecardTemplate> */
    #[Computed]
    public function variants(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return app(BrowseScorecardDirectory::class)->query(Auth::user(), $this->filter, $this->search)->where('game_key', $this->gameKey)
            ->with('author:id,name')->withAvg('ratings', 'rating')->withCount(['ratings', 'comments'])->orderBy('name')->orderBy('id')->paginate(15);
    }

    public function updatedFilter(): void { $this->resetPage(); }
    public function updatedSearch(): void { $this->resetPage(); }

    public function setHidden(int $id, bool $hidden, ManageScorecardDesigns $designs): void
    {
        $template = ScorecardTemplate::query()->where('game_key', $this->gameKey)->findOrFail($id);
        $designs->setHidden($template, Auth::user(), $hidden);
        unset($this->variants);
        $this->resetPage();
        $this->feedback = $hidden ? __('Design hidden for you. Restore it from Hidden designs.') : __('Design restored. It will appear in your directory again.');
        Flux::toast(variant: 'success', text: $this->feedback);
    }
}; ?>

<section class="flex min-w-0 flex-col gap-6">
    <flux:link :href="route('scorecard-designs.index', ['filter' => $filter, 'search' => $search])" wire:navigate class="self-start">{{ __('← All games') }}</flux:link>
    <div class="flex flex-col gap-5 sm:flex-row sm:items-center">
        <x-game-box-art :name="$this->gameDesign->game_name" :src="$this->gameDesign->game?->bgg_id ? $this->gameDesign->game->thumbnail_url : null" class="size-28 shrink-0 sm:size-40" />
        <div class="min-w-0 flex-1 space-y-3"><p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('ONE GAME. YOUR CHOICE OF RULES.') }}</p><flux:heading size="xl" level="1" class="break-words">{{ $this->gameDesign->game_name }}</flux:heading><flux:text>{{ __('Compare scoring variants, editions, and house rules before choosing a sheet. You can copy any design you can view and customize it.') }}</flux:text>
            <flux:button :href="route('scorecard-designs.build', ['gameName' => $this->gameDesign->game_name, 'game' => $this->gameDesign->game?->bgg_id ? $this->gameDesign->game_id : null])" wire:navigate variant="primary" icon="plus" class="min-h-11">{{ __('Create another variant') }}</flux:button>
        </div>
    </div>
    @if ($feedback !== '')<flux:callout variant="success" role="status"><flux:callout.text>{{ $feedback }}</flux:callout.text></flux:callout>@endif
    <flux:card class="space-y-4 rounded-2xl!">
        <flux:input wire:model.live.debounce.300ms="search" type="search" :label="__('Find a variant')" maxlength="150" placeholder="{{ __('Base game, expansion, house rules…') }}" />
        <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Show variants') }}">
            @foreach (['published' => __('Shared variants'), 'mine' => __('My variants'), 'hidden' => __('Hidden designs')] as $value => $label)<flux:button wire:click="$set('filter', '{{ $value }}')" :variant="$filter === $value ? 'primary' : 'outline'" :aria-pressed="$filter === $value ? 'true' : 'false'" wire:key="variants-filter-{{ $value }}">{{ $label }}</flux:button>@endforeach
        </div>
    </flux:card>
    <div class="flex flex-wrap items-center justify-between gap-2"><flux:heading size="lg" level="2">{{ $filter === 'hidden' ? __('Your hidden variants') : __('Scorecard variants') }}</flux:heading><flux:text size="sm" role="status">{{ trans_choice(':count variant|:count variants', $this->variants->total()) }}</flux:text></div>
    <div class="min-w-0 overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="block w-full text-left text-sm md:table">
            <caption class="sr-only">{{ __('Scorecard variants for :game', ['game' => $this->gameDesign->game_name]) }}</caption>
            <thead class="hidden bg-zinc-50 text-zinc-600 md:table-header-group dark:bg-zinc-800 dark:text-zinc-300"><tr><th scope="col" class="p-4">{{ __('Variant') }}</th><th scope="col" class="p-4">{{ __('Author') }}</th><th scope="col" class="p-4">{{ __('Rating') }}</th><th scope="col" class="p-4">{{ __('Comments') }}</th><th scope="col" class="p-4"><span class="sr-only">{{ __('Visibility') }}</span></th></tr></thead>
            <tbody class="block md:table-row-group">
                @forelse ($this->variants as $design)
                    <tr wire:key="variant-{{ $design->id }}" class="grid min-w-0 grid-cols-2 gap-x-3 gap-y-4 border-t border-zinc-100 p-4 first:border-t-0 md:table-row md:p-0 dark:border-zinc-800">
                        <td class="min-w-0 md:max-w-xs md:p-4"><flux:link :href="route('scorecard-designs.show', $design)" wire:navigate class="break-words font-semibold">{{ $design->name }}</flux:link>@if ($design->description)<p class="mt-2 line-clamp-2 break-words text-xs text-zinc-600 dark:text-zinc-300">{{ $design->description }}</p>@endif @unless ($design->published_at)<flux:badge size="sm" class="mt-2">{{ $design->group_id ? __('Group design') : __('Private draft') }}</flux:badge>@endunless</td>
                        <td class="min-w-0 md:p-4"><span class="mb-1 block text-xs text-zinc-500 md:hidden dark:text-zinc-400">{{ __('Author') }}</span><span class="break-words">{{ $design->author?->name ?? __('Deleted account') }}</span></td>
                        <td class="min-w-0 md:p-4"><span class="mb-1 block text-xs text-zinc-500 md:hidden dark:text-zinc-400">{{ __('Rating') }}</span><x-scorecard-rating :rating="$design->ratings_avg_rating" :count="$design->ratings_count" /></td>
                        <td class="md:p-4"><flux:link :href="route('scorecard-designs.show', $design).'#design-comments'" wire:navigate class="inline-flex min-h-11 items-center gap-2" :aria-label="__(':count comments on :variant', ['count' => $design->comments_count, 'variant' => $design->name])"><flux:icon.chat-bubble-left class="size-4" />{{ $design->comments_count }}</flux:link></td>
                        <td class="col-span-2 md:p-4"><flux:button variant="ghost" icon="{{ $filter === 'hidden' ? 'eye' : 'eye-slash' }}" wire:click="setHidden({{ $design->id }}, {{ $filter === 'hidden' ? 'false' : 'true' }})" :aria-label="__(':action :variant', ['action' => $filter === 'hidden' ? __('Restore') : __('Hide'), 'variant' => $design->name])">{{ $filter === 'hidden' ? __('Restore') : __('Hide for me') }}</flux:button></td>
                    </tr>
                @empty
                    <tr class="block md:table-row"><td colspan="5" class="block space-y-3 p-8 text-center md:table-cell"><flux:heading level="3">{{ __('No matching variants') }}</flux:heading><flux:text>{{ __('Try another filter or search. Hiding a design only affects your account; it never deletes a shared design or an existing session sheet.') }}</flux:text></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <flux:pagination :paginator="$this->variants" />
    @if ($this->gameDesign->game?->bgg_id)<x-bgg-attribution />@endif
</section>
