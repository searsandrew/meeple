<?php

use App\Actions\ManageScorecardDesigns;
use App\Actions\ScorecardLayouts;
use App\Models\ScorecardTemplate;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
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
    public array $sampleValues = [];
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
    public function hiddenForMe(): bool
    {
        return $this->design->hiddenBy()->where('users.id', Auth::id())->exists();
    }

    public function toggleHidden(ManageScorecardDesigns $designs): void
    {
        $hidden = ! $this->hiddenForMe;
        $designs->setHidden($this->design, Auth::user(), $hidden);
        unset($this->hiddenForMe);
        Flux::toast(variant: 'success', text: $hidden ? __('Design hidden for you. Restore it from Hidden designs.') : __('Design restored.'));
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

    #[Computed]
    public function sampleInputs(): array
    {
        return $this->layouts->inputs($this->design->definition);
    }

    /** @return array{scores: list<string>, total: string}|null */
    #[Computed]
    public function sampleResult(): ?array
    {
        try {
            $scores = $this->layouts->score($this->design->definition, $this->sampleValues);
        } catch (ValidationException) {
            return null;
        }

        return ['scores' => $scores, 'total' => $this->layouts->points(array_sum(array_map($this->layouts->cents(...), $scores)))];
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

<section class="flex min-w-0 flex-col gap-6">
    <flux:link :href="route('scorecard-designs.game', ['gameKey' => $this->design->game_key, 'filter' => ! $this->design->published_at && ! $this->design->group_id ? 'mine' : 'published'])" wire:navigate class="self-start">{{ __('← Game variants') }}</flux:link>
    <div class="flex flex-col items-start justify-between gap-4 sm:flex-row">
        <div class="min-w-0 flex-1 space-y-2"><p class="break-words text-xs font-semibold tracking-widest text-accent-content">{{ $this->design->game_name }}</p><flux:heading size="xl" level="1" class="break-words">{{ $this->design->name }}</flux:heading><flux:text class="break-words">{{ __('By :author', ['author' => $this->design->author?->name ?? __('Deleted account')]) }}</flux:text></div>
        <flux:badge :color="$this->design->published_at ? 'teal' : 'zinc'">{{ $this->design->published_at ? __('Published') : ($this->design->group_id ? __('Group design') : __('Private draft')) }}</flux:badge>
    </div>
    <div class="flex flex-wrap gap-2"><flux:badge size="sm" color="amber">{{ $this->design->ratings_count ? __(':average / 5 (:count ratings)', ['average' => number_format((float) $this->design->ratings_avg_rating, 1), 'count' => $this->design->ratings_count]) : __('No ratings yet') }}</flux:badge><flux:badge size="sm">{{ trans_choice(':count category|:count categories', count($this->rules)) }}</flux:badge><flux:link href="#design-comments" class="text-sm">{{ trans_choice(':count comment|:count comments', $this->comments->total()) }}</flux:link></div>
    <div class="grid items-start gap-6 lg:grid-cols-3">
        <aside class="space-y-4 lg:col-start-3 lg:row-start-1 lg:sticky lg:top-24" aria-label="{{ __('Use or customize this design') }}">
            <flux:card class="space-y-3 rounded-2xl!">@if ($this->hiddenForMe)<flux:text role="status">{{ __('Hidden from your directory and new-sheet choices. Existing session sheets are still available.') }}</flux:text>@endif<flux:button wire:click="toggleHidden" :icon="$this->hiddenForMe ? 'eye' : 'eye-slash'" class="min-h-11 w-full">{{ $this->hiddenForMe ? __('Restore design') : __('Hide for me') }}</flux:button></flux:card>
            <div class="space-y-4 rounded-2xl bg-teal-900 p-5 text-white dark:bg-teal-950"><div><flux:heading level="2" size="lg" class="text-white!">{{ __('Bring it to the table') }}</flux:heading><p class="mt-2 text-sm text-teal-100">{{ __('Use these rules as they are, or make a private copy to customize.') }}</p></div><flux:button :href="route('game-nights.index')" wire:navigate class="min-h-11 w-full bg-amber-200! text-teal-950!">{{ __('Choose a game night') }}</flux:button><p class="text-xs text-teal-100">{{ __('After your game night starts, the host can choose this design by name in Digital scorecards.') }}</p></div>
            <flux:card class="space-y-3 rounded-2xl!"><flux:button wire:click="copyDesign" icon="document-duplicate" class="min-h-11 w-full">{{ __('Copy and customize') }}</flux:button><flux:text size="sm">{{ __('Your copy starts private. Changes to your copy leave the original and existing game sheets unchanged.') }}</flux:text>@can('update', $this->design)<flux:button :href="route('scorecard-designs.edit', $this->design)" wire:navigate icon="pencil-square" class="min-h-11 w-full">{{ __('Edit your design') }}</flux:button>@endcan</flux:card>
            @can('review', $this->design)
                @if ($this->design->user_id !== auth()->id())
                    <flux:card class="space-y-4 rounded-2xl! border-t-4! border-t-coral!"><flux:heading level="2">{{ __('Rate this design') }}</flux:heading><form wire:submit="rate" class="space-y-3"><flux:select wire:model="rating" :label="__('Your rating')"><flux:select.option value="">{{ __('Choose a rating') }}</flux:select.option>@foreach ([1, 2, 3, 4, 5] as $value)<flux:select.option :value="$value" wire:key="rating-{{ $value }}">{{ __(':rating / 5', ['rating' => $value]) }}</flux:select.option>@endforeach</flux:select><flux:button type="submit" variant="primary" class="min-h-11 w-full">{{ __('Save rating') }}</flux:button></form></flux:card>
                @endif
            @endcan
            <flux:error name="design" />
        </aside>
        <div class="min-w-0 space-y-6 lg:col-span-2 lg:col-start-1 lg:row-start-1">
            <flux:card class="space-y-4 rounded-2xl!">
                <flux:heading level="2" size="lg">{{ __('Edition & notes') }}</flux:heading>
                <flux:text class="whitespace-pre-wrap break-words">{{ $this->design->description ?: __('No edition notes provided. Check the scoring categories against the edition you are playing.') }}</flux:text>
                @if ($this->sourceVisible)<flux:text size="sm">{{ __('Copied from') }} <flux:link :href="route('scorecard-designs.show', $this->design->source)" wire:navigate>{{ $this->design->source->name }}</flux:link></flux:text>@elseif ($this->design->source_id)<flux:text size="sm">{{ __('Based on another player’s design.') }}</flux:text>@endif
            </flux:card>
            <section class="space-y-4" aria-labelledby="rules-heading">
                <div><flux:heading level="2" size="lg" id="rules-heading">{{ __('Scoring rules') }}</flux:heading><flux:text size="sm" class="mt-2">{{ $this->design->definition['direction'] === 'highest' ? __('Highest total wins.') : __('Lowest total wins.') }} {{ $this->design->definition['tieLabel'] === '' ? __('Equal totals share victory.') : __('Tie-breaker: :label (:rule). Remaining ties share victory.', ['label' => $this->design->definition['tieLabel'], 'rule' => $this->design->definition['tieDirection'] === 'highest' ? __('most wins') : __('fewest wins')]) }}</flux:text></div>
                @foreach ($this->rules as $index => $rule)
                    <flux:card wire:key="design-rule-{{ $index }}" class="min-w-0 space-y-3 rounded-2xl!">
                        <div class="flex flex-wrap items-center justify-between gap-2"><flux:heading level="3" class="min-w-0 break-words">{{ $this->design->definition['categories'][$index] }}</flux:heading><flux:badge size="sm" color="teal">{{ match ($rule['type']) { 'points' => __('Direct points'), 'count' => __('Item count'), 'threshold' => __('Thresholds'), 'sets' => __('Matching sets') } }}</flux:badge></div>
                        <flux:text size="sm" class="break-words">{{ __('Inputs: :labels', ['labels' => implode(', ', $rule['inputs'])]) }}</flux:text>
                        @if ($rule['type'] === 'points')<flux:text size="sm">{{ __('Direct points, including negative penalties.') }}</flux:text>@endif
                        @if ($rule['type'] === 'count')<flux:text size="sm">{{ __(':points points per :count items, rounded down to complete groups.', ['points' => $rule['factor'], 'count' => $rule['divisor']]) }}</flux:text>@endif
                        @if ($rule['type'] === 'sets')<flux:text size="sm">{{ __(':points points per complete set.', ['points' => $rule['factor']]) }} {{ $rule['squares'] ? __('Also adds the square of each type’s count.') : '' }}</flux:text>@endif
                        @if ($rule['type'] === 'threshold')<dl class="space-y-2">@foreach ($rule['thresholds'] as $threshold)<div wire:key="threshold-{{ $index }}-{{ $loop->index }}" class="flex justify-between gap-4 rounded-lg bg-canvas px-3 py-2 text-sm dark:bg-zinc-800"><dt>{{ __(':minimum or more', ['minimum' => $threshold['minimum']]) }}</dt><dd class="font-semibold tabular-nums">{{ __(':points points', ['points' => $threshold['points']]) }}</dd></div>@endforeach</dl>@endif
                    </flux:card>
                @endforeach
            </section>
            <flux:card class="rounded-2xl!">
                <details wire:ignore.self>
                    <summary class="flex min-h-11 cursor-pointer items-center justify-between gap-3 font-medium text-accent-content">{{ __('Try sample scoring') }}<flux:icon.calculator class="size-5 shrink-0" /></summary>
                    <div class="space-y-4 pt-4"><flux:text size="sm">{{ __('Test a sample player with this design. These values are a preview and are not saved to any game night.') }}</flux:text>
                        <div class="grid gap-4 sm:grid-cols-2">@foreach ($this->sampleInputs as $index => $input)<div wire:key="sample-field-{{ $index }}"><flux:input wire:model.live.debounce.400ms="sampleValues.{{ $index }}" type="number" :step="$input['integer'] ? '1' : '0.01'" :min="$input['integer'] ? '0' : '-1000000'" max="1000000" :inputmode="$input['integer'] ? 'numeric' : 'text'" :label="$input['label']" :description="$input['integer'] ? __('Whole count, including zero') : __('Points, including negative decimals')" class="[&_input]:min-h-12 [&_input]:text-lg!" /></div>@endforeach</div>
                        <div class="rounded-xl bg-teal-50 p-4 text-teal-950 dark:bg-teal-950 dark:text-teal-100" aria-live="polite"><p class="text-xs font-semibold">{{ __('SAMPLE TOTAL') }}</p><p class="mt-1 text-3xl font-semibold tabular-nums">{{ $this->sampleResult['total'] ?? '—' }}</p>@if ($this->sampleResult === null)<p class="mt-2 text-sm">{{ __('Complete each sample input with a valid value to calculate a total.') }}</p>@else<dl class="mt-4 space-y-2">@foreach ($this->sampleResult['scores'] as $index => $score)<div wire:key="sample-category-{{ $index }}" class="flex justify-between gap-3 text-sm"><dt class="min-w-0 break-words">{{ $this->design->definition['categories'][$index] }}</dt><dd class="shrink-0 font-semibold tabular-nums">{{ $score }}</dd></div>@endforeach</dl>@endif</div>
                        @if ($this->design->definition['tieLabel'] !== '')<flux:text size="sm">{{ __('The tie-breaker count is separate and is not added to this total.') }}</flux:text>@endif
                    </div>
                </details>
            </flux:card>
            <section id="design-comments" class="scroll-mt-24 space-y-4" aria-labelledby="comments-heading">
                <div><flux:heading level="2" size="lg" id="comments-heading">{{ __('Comments') }}</flux:heading><flux:text size="sm" class="mt-1">{{ __('Share edition notes, scoring questions, or feedback from your table.') }}</flux:text></div>
                @can('review', $this->design)
                    <flux:card class="rounded-2xl!"><form wire:submit="comment" class="space-y-3"><flux:textarea wire:model="body" :label="__('Discuss this design')" placeholder="{{ __('What worked well? Which edition did you play?') }}" maxlength="2000" rows="3" /><flux:button type="submit" variant="primary" class="min-h-11">{{ __('Post comment') }}</flux:button></form></flux:card>
                @endcan
                @forelse ($this->comments as $comment)
                    <flux:card wire:key="design-comment-{{ $comment->id }}" class="space-y-3 rounded-2xl!"><div class="flex flex-wrap items-center justify-between gap-2"><p class="min-w-0 break-words text-sm font-semibold">{{ $comment->author?->name ?? __('Deleted account') }}</p><time class="text-xs text-zinc-500 dark:text-zinc-400" datetime="{{ $comment->created_at->toIso8601String() }}">{{ $comment->created_at->toDateString() }}</time></div><flux:text class="whitespace-pre-wrap break-words">{{ $comment->body }}</flux:text>@if ($comment->user_id === auth()->id())<flux:button variant="ghost" wire:click="removeComment({{ $comment->id }})" wire:confirm="{{ __('Remove your comment?') }}" class="min-h-11">{{ __('Remove comment') }}</flux:button>@endif</flux:card>
                @empty<flux:card class="rounded-2xl! bg-canvas! dark:bg-zinc-900!"><flux:text>{{ __('No comments yet.') }}</flux:text></flux:card>@endforelse
                <flux:pagination :paginator="$this->comments" />
            </section>
        </div>
    </div>
</section>
