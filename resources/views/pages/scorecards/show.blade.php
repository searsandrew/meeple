<?php

use App\Actions\ManageScorecards;
use App\Actions\ScorecardLayouts;
use App\Models\Scorecard;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Scorecard')] class extends Component {
    #[Locked]
    public int $scorecardId;
    #[Locked]
    public int $reviewRevision;
    #[Locked]
    public ?int $editingEntryId = null;
    #[Locked]
    public ?int $entryRevision = null;
    public array $scores = [];
    public int|string|null $tieValue = '';
    protected ManageScorecards $cards;

    public function boot(ManageScorecards $cards): void
    {
        $this->cards = $cards;
    }

    public function mount(Scorecard $scorecard): void
    {
        $this->authorize('view', $scorecard);
        $this->scorecardId = $scorecard->id;
        $this->reviewRevision = $scorecard->revision;
    }

    #[Computed]
    public function scorecard(): Scorecard
    {
        $card = Scorecard::query()->with(['gameNight.group', 'entries.user'])->findOrFail($this->scorecardId);
        $this->authorize('view', $card);

        return $card;
    }

    #[Computed]
    public function results(): array
    {
        return $this->cards->results($this->scorecard);
    }

    #[Computed]
    public function inputs(): array
    {
        return app(ScorecardLayouts::class)->inputs($this->scorecard->definition);
    }

    #[Computed]
    public function scoringRules(): array
    {
        return app(ScorecardLayouts::class)->rules($this->scorecard->definition);
    }

    /** @return array{scores: list<string>, total: string}|null */
    #[Computed]
    public function preview(): ?array
    {
        if ($this->editingEntryId === null) {
            return null;
        }
        $layouts = app(ScorecardLayouts::class);
        try {
            $scores = $layouts->score($this->scorecard->definition, $this->scores);
        } catch (ValidationException) {
            return null;
        }

        return ['scores' => $scores, 'total' => $layouts->points(array_sum(array_map($layouts->cents(...), $scores)))];
    }

    public function editEntry(int $entryId): void
    {
        $card = $this->scorecard;
        $this->authorize('enterScores', $card);
        if ($this->editingEntryId !== null && $this->editingEntryId !== $entryId) {
            throw ValidationException::withMessages(['scores' => __('Save or discard the current entry before switching players.')]);
        }
        $entry = $card->entries()->findOrFail($entryId);
        abort_unless($card->gameNight->host_id === Auth::id() || $entry->user_id === Auth::id(), 403);
        $this->editingEntryId = $entry->id;
        $this->entryRevision = $entry->revision;
        $this->scores = $entry->inputs ?? $entry->scores ?? array_fill(0, count($this->inputs), '');
        $this->tieValue = $entry->tie_value ?? '';
        $this->resetValidation();
    }

    public function saveEntry(): void
    {
        abort_if($this->editingEntryId === null || $this->entryRevision === null, 404);
        $this->cards->submit($this->scorecard, Auth::user(), $this->editingEntryId, $this->scores, $this->tieValue, $this->entryRevision);
        $this->discard();
        $this->refreshCard();
        Flux::toast(text: __('Scoring inputs saved.'));
    }

    public function discard(): void
    {
        $this->reset('editingEntryId', 'entryRevision', 'scores', 'tieValue');
        $this->resetValidation();
        unset($this->preview);
    }

    public function refreshCard(): void
    {
        unset($this->scorecard, $this->results);
        $this->reviewRevision = $this->scorecard->revision;
    }

    public function finalize(): void
    {
        $this->authorize('manage', $this->scorecard);
        if ($this->editingEntryId !== null) {
            throw ValidationException::withMessages(['scorecard' => __('Save or discard your open entry before finalizing.')]);
        }
        $this->cards->finalize($this->scorecard, Auth::user(), $this->reviewRevision);
        $this->discard();
        $this->refreshCard();
        Flux::toast(text: __('Results recorded in play history and group stats.'));
    }

    public function reopen(): void
    {
        $this->cards->reopen($this->scorecard, Auth::user(), $this->reviewRevision);
        $this->refreshCard();
        Flux::toast(text: __('Scorecard reopened for corrections.'));
    }
}; ?>

<section class="mx-auto flex w-full min-w-0 max-w-6xl flex-col gap-6" wire:poll.15s="refreshCard">
    <flux:link :href="route('game-nights.show', $this->scorecard->gameNight)" wire:navigate class="self-start">{{ __('← Back to game night') }}</flux:link>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0 space-y-2">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('AT THE TABLE') }}</p>
            <flux:heading size="xl" level="1" class="break-words">{{ $this->scorecard->game_name }}</flux:heading>
            <flux:text class="break-words">{{ $this->scorecard->definition['name'] }}</flux:text>
        </div>
        <flux:badge :color="$this->scorecard->finalized_at ? 'teal' : 'amber'">{{ $this->scorecard->finalized_at ? __('Finalized') : ($this->scorecard->game_play_id ? __('Reopened — corrections pending') : __('Draft — not yet recorded')) }}</flux:badge>
    </div>
    @if ($this->scorecard->game_play_id && ! $this->scorecard->finalized_at)
        <flux:callout color="amber"><flux:callout.text>{{ __('Results are under correction. The last finalized results stay in history until the host finalizes again.') }}</flux:callout.text></flux:callout>
    @endif
    <div class="flex flex-col gap-4 rounded-2xl bg-teal-900 p-5 text-white sm:flex-row sm:items-center sm:justify-between dark:bg-teal-950">
        <div><p class="text-xs font-medium uppercase tracking-widest text-teal-200">{{ $this->scorecard->finalized_at ? __('Recorded results') : __('Saved scores') }}</p><p class="mt-2 text-lg font-semibold">{{ __('Players ready: :ready / :total', ['ready' => collect($this->results)->whereNotNull('total')->count(), 'total' => count($this->results)]) }}</p><p class="mt-1 text-sm text-teal-100">{{ $this->scorecard->definition['direction'] === 'highest' ? __('Highest total wins.') : __('Lowest total wins.') }}</p></div>
        <flux:button wire:click="refreshCard" icon="arrow-path" class="min-h-11 shrink-0 bg-white! text-teal-950!">{{ __('Refresh saved scores') }}</flux:button>
    </div>
    <details class="rounded-xl border border-zinc-200 px-4 py-2 dark:border-zinc-700">
        <summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium text-accent-content">{{ __('Scoring & tie-break rules') }}</summary>
        <div class="space-y-2 pb-3"><flux:text size="sm">{{ __('Enter each requested value, including zero. Counts are whole nonnegative numbers; direct points can include negative decimals. The design calculates category points and totals automatically.') }}</flux:text><flux:text size="sm">{{ $this->scorecard->definition['tieLabel'] === '' ? __('Equal totals share victory.') : __('Ties use :label (:rule); if still tied, victory is shared. Tie-breaker counts are not added to the score.', ['label' => $this->scorecard->definition['tieLabel'], 'rule' => $this->scorecard->definition['tieDirection'] === 'highest' ? __('most wins') : __('fewest wins')]) }}</flux:text></div>
    </details>
    <flux:error name="scorecard" />
    <div class="grid items-start gap-5 lg:grid-cols-2">
        @foreach ($this->scorecard->entries as $entry)
            @php
                $result = $this->results[$entry->id];
                $editing = $editingEntryId === $entry->id;
                $entryName = $entry->user?->name ?? __('Deleted player');
            @endphp
            <article wire:key="scorecard-entry-{{ $entry->id }}" @class(['min-w-0 space-y-5 rounded-2xl border bg-white p-4 sm:p-6 dark:bg-zinc-900', 'border-teal-600 ring-1 ring-teal-600 lg:col-span-2 dark:border-teal-300 dark:ring-teal-300' => $editing, 'border-amber-300 dark:border-amber-800' => !$editing && $result['winner'], 'border-zinc-200 dark:border-zinc-700' => !$editing && !$result['winner']])>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 space-y-2">
                        <flux:heading size="lg" level="2" class="break-words">{{ $entryName }} @if ($entry->user_id === auth()->id())<span class="text-sm font-normal text-accent-content">{{ __('(you)') }}</span>@endif</flux:heading>
                        <div class="flex flex-wrap gap-2">
                            <flux:badge size="sm" :color="$entry->scores !== null ? 'teal' : 'zinc'">{{ $entry->scores !== null ? __('Saved') : __('Awaiting complete entry') }}</flux:badge>
                            @if ($result['winner'])<flux:badge size="sm" color="amber">{{ $this->scorecard->finalized_at ? __('Winner') : __('Projected winner') }}</flux:badge>@endif
                        </div>
                    </div>
                    <div class="rounded-xl bg-canvas px-4 py-2 text-right dark:bg-zinc-800"><p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Saved total') }}</p><p class="mt-1 text-2xl font-semibold tabular-nums">{{ $result['total'] ?? '—' }}</p><span class="sr-only">{{ $result['total'] !== null ? __('Total: :score', ['score' => $result['total']]) : '' }}</span></div>
                </div>
                @if ($editing)
                    <form wire:submit="saveEntry" class="space-y-5">
                        <div class="rounded-xl bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100" role="status">{{ __('You’re editing a draft. Changes are saved only when you press Save scores.') }}</div>
                        @if ($entryRevision !== $entry->revision)
                            <flux:callout color="amber"><flux:callout.heading>{{ __('Saved scores changed') }}</flux:callout.heading><flux:callout.text>{{ __('Your draft is still here. Reload the saved entry before making corrections so you do not overwrite another update.') }}</flux:callout.text><flux:button type="button" wire:click="editEntry({{ $entry->id }})" wire:confirm="{{ __('Replace your draft with the latest saved scores?') }}" class="mt-3 min-h-11">{{ __('Reload saved entry') }}</flux:button></flux:callout>
                        @endif
                        @php($offset = 0)
                        @foreach ($this->scoringRules as $categoryIndex => $rule)
                            <fieldset wire:key="scoring-category-{{ $entry->id }}-{{ $categoryIndex }}" class="min-w-0 space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                                <legend class="max-w-full break-words px-2 text-sm font-semibold">{{ $this->scorecard->definition['categories'][$categoryIndex] }}</legend>
                                <div class="grid gap-4 sm:grid-cols-2">
                                    @foreach ($rule['inputs'] as $inputIndex => $inputLabel)
                                        @php($index = $offset + $inputIndex)
                                        <flux:input wire:model.live.debounce.400ms="scores.{{ $index }}" type="number" :step="$rule['type'] === 'points' ? '0.01' : '1'" :min="$rule['type'] === 'points' ? '-1000000' : '0'" max="1000000" :inputmode="$rule['type'] === 'points' ? 'text' : 'numeric'" :label="$inputLabel" :description="$rule['type'] === 'points' ? __('Points · negatives and decimals allowed') : __('Count · whole numbers, including zero')" wire:key="input-category-{{ $entry->id }}-{{ $index }}" class="[&_input]:min-h-12 [&_input]:text-lg!" wire:loading.attr="disabled" wire:target="saveEntry" />
                                    @endforeach
                                </div>
                                <p class="break-words text-xs text-zinc-500 dark:text-zinc-400">
                                    @if ($rule['type'] === 'points'){{ __('These points are added directly to the total.') }}
                                    @elseif ($rule['type'] === 'count'){{ __('For every :divisor counted, add :factor to the score.', ['divisor' => $rule['divisor'], 'factor' => $rule['factor']]) }}
                                    @elseif ($rule['type'] === 'threshold'){{ __('The highest reached threshold determines this category’s points.') }}
                                    @else{{ __('Each complete set is worth :factor points.', ['factor' => $rule['factor']]) }} @if ($rule['squares']){{ __('The square of each count is also added.') }}@endif
                                    @endif
                                </p>
                                @if ($rule['type'] === 'threshold')
                                    <details><summary class="flex min-h-11 cursor-pointer items-center text-xs font-medium text-accent-content">{{ __('View thresholds') }}</summary><div class="flex flex-wrap gap-2">@foreach ($rule['thresholds'] as $thresholdIndex => $threshold)<flux:badge size="sm" wire:key="threshold-{{ $entry->id }}-{{ $categoryIndex }}-{{ $thresholdIndex }}">{{ $threshold['minimum'] }} → {{ $threshold['points'] }}</flux:badge>@endforeach</div></details>
                                @endif
                                @if ($this->preview !== null)<p class="text-sm font-medium text-accent-content">{{ __('Category preview: :score', ['score' => $this->preview['scores'][$categoryIndex]]) }}</p>@endif
                            </fieldset>
                            @php($offset += count($rule['inputs']))
                        @endforeach
                        @if ($this->scorecard->definition['tieLabel'] !== '')
                            <div class="rounded-xl bg-canvas p-4 dark:bg-zinc-800"><flux:input wire:model.live.debounce.400ms="tieValue" type="number" min="0" max="1000000" step="1" inputmode="numeric" :label="$this->scorecard->definition['tieLabel']" :description="__('Tie-breaker only; not added to your score.')" class="[&_input]:min-h-12 [&_input]:text-lg!" /></div>
                        @endif
                        <div class="rounded-xl bg-teal-50 p-4 dark:bg-teal-950" aria-live="polite"><p class="text-xs font-medium text-accent-content">{{ __('UNSAVED PREVIEW') }}</p><p class="mt-1 text-3xl font-semibold tabular-nums text-teal-950 dark:text-teal-100">{{ $this->preview['total'] ?? '—' }}</p><p class="mt-2 text-sm text-teal-800 dark:text-teal-200">{{ $this->preview === null ? __('Complete every category with a valid value to see your calculated total.') : __('Category points are calculated from this design. Save to share your score with the table.') }}</p></div>
                        <div role="alert"><flux:error name="scores" /><flux:error name="scores.*" /><flux:error name="tieValue" /></div>
                        <div class="sticky bottom-24 z-20 flex flex-wrap items-center gap-2 rounded-xl border border-teal-900/10 bg-white/95 p-3 shadow-lg backdrop-blur lg:bottom-4 dark:border-zinc-700 dark:bg-zinc-900/95">
                            <flux:button type="submit" variant="primary" class="min-h-12 flex-1" wire:loading.attr="disabled" wire:target="saveEntry" :disabled="$entryRevision !== $entry->revision">{{ __('Save scores') }}</flux:button>
                            <flux:button type="button" wire:click="discard" wire:confirm="{{ __('Discard this draft and keep the last saved scores?') }}" class="min-h-12" wire:loading.attr="disabled" wire:target="saveEntry">{{ __('Discard') }}</flux:button>
                            <span wire:loading wire:target="saveEntry" role="status" class="w-full text-sm text-accent-content">{{ __('Saving your scores…') }}</span>
                        </div>
                    </form>
                @else
                    <dl class="space-y-2">
                        @foreach ($this->scorecard->definition['categories'] as $index => $label)
                            <div wire:key="category-value-{{ $entry->id }}-{{ $index }}" class="flex items-baseline justify-between gap-4 border-b border-zinc-100 py-2 text-sm dark:border-zinc-800"><dt class="min-w-0 break-words text-zinc-600 dark:text-zinc-400">{{ $label }}</dt><dd class="shrink-0 font-semibold tabular-nums">{{ $entry->scores[$index] ?? '—' }}</dd></div>
                        @endforeach
                    </dl>
                    @if ($this->scorecard->definition['tieLabel'] !== '')<p class="break-words text-sm text-zinc-600 dark:text-zinc-400">{{ $this->scorecard->definition['tieLabel'] }}: {{ $entry->tie_value ?? '—' }}</p>@endif
                    @if (isset($this->scorecard->definition['rules']) && $entry->inputs !== null)
                        <details><summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium text-accent-content">{{ __('View saved scoring inputs') }}</summary><dl class="space-y-2 pt-2">@foreach ($this->inputs as $index => $input)<div wire:key="saved-input-{{ $entry->id }}-{{ $index }}" class="flex justify-between gap-3 text-sm"><dt class="min-w-0 break-words">{{ $input['label'] }}</dt><dd class="tabular-nums">{{ $entry->inputs[$index] ?? '—' }}</dd></div>@endforeach</dl></details>
                    @endif
                    @can('enterScores', $this->scorecard)
                        @if ($entry->user_id === auth()->id() || $this->scorecard->gameNight->host_id === auth()->id())
                            <flux:button wire:click="editEntry({{ $entry->id }})" :aria-label="__('Enter scores for :name', ['name' => $entryName])" :disabled="$editingEntryId !== null" :variant="$entry->user_id === auth()->id() ? 'primary' : 'outline'" class="min-h-12 w-full">{{ $entry->scores !== null ? __('Correct saved scores') : __('Enter scores') }}</flux:button>
                        @endif
                    @endcan
                @endif
            </article>
        @endforeach
    </div>
    @can('manage', $this->scorecard)
        <flux:card class="space-y-4 rounded-2xl! border-t-4! border-t-coral!">
            <div><flux:heading size="lg" level="2">{{ __('Host controls') }}</flux:heading><flux:text class="mt-2">{{ __('Only finalized results appear in play history and standings.') }}</flux:text></div>
            @if ($this->scorecard->finalized_at)
                <flux:button wire:click="reopen" class="min-h-11">{{ __('Reopen for corrections') }}</flux:button>
            @else
                <flux:text>{{ $editingEntryId !== null ? __('Save or discard your open entry before finalizing.') : __('Review each saved total and the projected winner before recording this play.') }}</flux:text>
                <flux:button wire:click="finalize" variant="primary" :disabled="$editingEntryId !== null || collect($this->results)->contains(fn ($result) => $result['total'] === null) || $this->results === []" class="min-h-12">{{ __('Finalize and record play') }}</flux:button>
            @endif
        </flux:card>
    @endcan
</section>
