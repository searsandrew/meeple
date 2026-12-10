<?php

use App\Actions\ManageScorecardDesigns;
use App\Actions\ScorecardLayouts;
use App\Models\ScorecardTemplate;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Scorecard design')] class extends Component {
    use WithPagination;

    #[Locked]
    public int $templateId;
    public string $body = '';
    public int|string $rating = '';
    protected ScorecardLayouts $layouts;

    public function boot(ScorecardLayouts $layouts): void
    {
        $this->layouts = $layouts;
    }

    public function mount(ScorecardTemplate $template): void
    {
        $this->authorize('view', $template);
        $this->templateId = $template->id;
        $this->rating = $template->ratings()->where('user_id', Auth::id())->value('rating') ?? '';
    }

    #[Computed]
    public function design(): ScorecardTemplate
    {
        $template = ScorecardTemplate::query()->with(['author', 'source'])->withAvg('ratings', 'rating')->withCount('ratings')->findOrFail($this->templateId);
        $this->authorize('view', $template);

        return $template;
    }

    #[Computed]
    public function rules(): array
    {
        return $this->layouts->rules($this->design->definition);
    }

    #[Computed]
    public function comments(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return $this->design->comments()->with('author:id,name')->latest('id')->paginate(15);
    }

    #[Computed]
    public function sourceVisible(): bool
    {
        return $this->design->source !== null && Auth::user()->can('view', $this->design->source);
    }

    public function copyDesign(ManageScorecardDesigns $designs): void
    {
        $copy = $designs->copy($this->design, Auth::user());
        $this->redirectRoute('scorecard-designs.edit', ['template' => $copy], navigate: true);
    }

    public function rate(ManageScorecardDesigns $designs): void
    {
        $designs->rate($this->design, Auth::user(), $this->rating);
        unset($this->design);
        Flux::toast(text: __('Rating saved.'));
    }

    public function comment(ManageScorecardDesigns $designs): void
    {
        $designs->comment($this->design, Auth::user(), $this->body);
        $this->body = '';
        $this->resetPage();
        unset($this->comments);
        Flux::toast(text: __('Comment posted.'));
    }

    public function removeComment(int $commentId, ManageScorecardDesigns $designs): void
    {
        $designs->removeComment($this->design, Auth::user(), $commentId);
        unset($this->comments);
    }
}; ?>

<section class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <flux:breadcrumbs><flux:breadcrumbs.item :href="route('scorecard-designs.index')" wire:navigate>{{ __('Scorecard directory') }}</flux:breadcrumbs.item><flux:breadcrumbs.item>{{ __('Design') }}</flux:breadcrumbs.item></flux:breadcrumbs>
    <div class="space-y-2">
        <flux:heading size="xl" level="1" class="break-words">{{ $this->design->name }}</flux:heading>
        <flux:text class="break-words">{{ $this->design->game_name }} · {{ __('By :author', ['author' => $this->design->author?->name ?? __('Deleted account')]) }}</flux:text>
        <flux:badge>{{ $this->design->published_at ? __('Published') : __('Private draft') }}</flux:badge>
        <flux:text class="whitespace-pre-wrap break-words">{{ $this->design->description }}</flux:text>
        @if ($this->sourceVisible)<flux:text>{{ __('Copied from') }} <flux:link :href="route('scorecard-designs.show', $this->design->source)" wire:navigate>{{ $this->design->source->name }}</flux:link></flux:text>@elseif ($this->design->source_id)<flux:text>{{ __('Based on another player’s design.') }}</flux:text>@endif
        <flux:text>{{ $this->design->ratings_count ? __(':average / 5 (:count ratings)', ['average' => number_format((float) $this->design->ratings_avg_rating, 1), 'count' => $this->design->ratings_count]) : __('No ratings yet') }}</flux:text>
    </div>
    <div class="flex flex-wrap gap-3">
        <flux:button wire:click="copyDesign">{{ __('Copy and customize') }}</flux:button>
        @can('update', $this->design)<flux:button :href="route('scorecard-designs.edit', $this->design)" wire:navigate>{{ __('Edit your design') }}</flux:button>@endcan
        <flux:button :href="route('game-nights.index')" wire:navigate>{{ __('Go to game nights') }}</flux:button>
    </div>
    <flux:text>{{ __('The host can select this design by name when starting a scorecard on a game night. Published designs work across all groups.') }}</flux:text>
    <flux:card class="space-y-4">
        <flux:heading level="2">{{ __('Scoring rules') }}</flux:heading>
        <flux:text>{{ $this->design->definition['direction'] === 'highest' ? __('Highest total wins.') : __('Lowest total wins.') }} {{ $this->design->definition['tieLabel'] === '' ? __('Equal totals share victory.') : __('Tie-breaker: :label (:rule). Remaining ties share victory.', ['label' => $this->design->definition['tieLabel'], 'rule' => $this->design->definition['tieDirection'] === 'highest' ? __('most wins') : __('fewest wins')]) }}</flux:text>
        @foreach ($this->rules as $index => $rule)
            <div wire:key="design-rule-{{ $index }}" class="space-y-1 break-words">
                <flux:heading>{{ $this->design->definition['categories'][$index] }}</flux:heading>
                <flux:text>{{ __('Inputs: :labels', ['labels' => implode(', ', $rule['inputs'])]) }}</flux:text>
                @if ($rule['type'] === 'points')<flux:text>{{ __('Direct points, including negative penalties.') }}</flux:text>@endif
                @if ($rule['type'] === 'count')<flux:text>{{ __(':points points per :count items, rounded down to complete groups.', ['points' => $rule['factor'], 'count' => $rule['divisor']]) }}</flux:text>@endif
                @if ($rule['type'] === 'sets')<flux:text>{{ __(':points points per complete set.', ['points' => $rule['factor']]) }} {{ $rule['squares'] ? __('Also adds the square of each type’s count.') : '' }}</flux:text>@endif
                @if ($rule['type'] === 'threshold')@foreach ($rule['thresholds'] as $threshold)<flux:text wire:key="threshold-{{ $index }}-{{ $loop->index }}">{{ __(':minimum or more: :points points', ['minimum' => $threshold['minimum'], 'points' => $threshold['points']]) }}</flux:text>@endforeach @endif
            </div>
        @endforeach
    </flux:card>
    <flux:error name="design" />
    @can('review', $this->design)
        @if ($this->design->user_id !== auth()->id())
            <form wire:submit="rate" class="flex flex-wrap items-end gap-3"><flux:select wire:model="rating" :label="__('Your rating')"><flux:select.option value="">{{ __('Choose a rating') }}</flux:select.option>@foreach ([1, 2, 3, 4, 5] as $value)<flux:select.option :value="$value" wire:key="rating-{{ $value }}">{{ __(':rating / 5', ['rating' => $value]) }}</flux:select.option>@endforeach</flux:select><flux:button type="submit">{{ __('Save rating') }}</flux:button></form>
        @endif
        <form wire:submit="comment" class="space-y-3"><flux:textarea wire:model="body" :label="__('Discuss this design')" maxlength="2000" /><flux:button type="submit">{{ __('Post comment') }}</flux:button></form>
    @endcan
    <flux:heading level="2" size="lg">{{ __('Comments') }}</flux:heading>
    @forelse ($this->comments as $comment)
        <flux:card wire:key="design-comment-{{ $comment->id }}" class="space-y-2">
            <flux:text>{{ $comment->author?->name ?? __('Deleted account') }} · {{ $comment->created_at->toDateString() }}</flux:text>
            <flux:text class="whitespace-pre-wrap break-words">{{ $comment->body }}</flux:text>
            @if ($comment->user_id === auth()->id())<flux:button wire:click="removeComment({{ $comment->id }})" wire:confirm="{{ __('Remove your comment?') }}">{{ __('Remove comment') }}</flux:button>@endif
        </flux:card>
    @empty<flux:text>{{ __('No comments yet.') }}</flux:text>@endforelse
    {{ $this->comments->links() }}
</section>
