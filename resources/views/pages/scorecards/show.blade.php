<?php

use App\Actions\ManageScorecards;
use App\Actions\ScorecardLayouts;
use App\Models\Scorecard;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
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

    public function editEntry(int $entryId): void
    {
        $card = $this->scorecard;
        $this->authorize('enterScores', $card);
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
    }

    public function refreshCard(): void
    {
        unset($this->scorecard, $this->results);
        $this->reviewRevision = $this->scorecard->revision;
    }

    public function finalize(): void
    {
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

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6" wire:poll.15s="refreshCard">
    <flux:breadcrumbs><flux:breadcrumbs.item :href="route('game-nights.show', $this->scorecard->gameNight)" wire:navigate>{{ $this->scorecard->gameNight->title }}</flux:breadcrumbs.item><flux:breadcrumbs.item>{{ __('Scorecard') }}</flux:breadcrumbs.item></flux:breadcrumbs>
    <div class="space-y-2">
        <flux:heading size="xl" level="1" class="break-words">{{ $this->scorecard->game_name }}</flux:heading>
        <flux:text class="break-words">{{ $this->scorecard->definition['name'] }}</flux:text>
        <flux:badge>{{ $this->scorecard->finalized_at ? __('Finalized') : ($this->scorecard->game_play_id ? __('Reopened — corrections pending') : __('Draft — not yet recorded')) }}</flux:badge>
        <flux:text>{{ __('Enter each requested value, including zero. Counts are whole nonnegative numbers; direct points can include negative decimals. The design calculates category points and totals automatically.') }}</flux:text>
        <flux:text>{{ $this->scorecard->definition['direction'] === 'highest' ? __('Highest total wins.') : __('Lowest total wins.') }} {{ $this->scorecard->definition['tieLabel'] === '' ? __('Equal totals share victory.') : __('Ties use :label (:rule); if still tied, victory is shared. Tie-breaker counts are not added to the score.', ['label' => $this->scorecard->definition['tieLabel'], 'rule' => $this->scorecard->definition['tieDirection'] === 'highest' ? __('most wins') : __('fewest wins')]) }}</flux:text>
        @if ($this->scorecard->game_play_id && ! $this->scorecard->finalized_at)<flux:callout><flux:callout.text>{{ __('Results are under correction. The last finalized results stay in history until the host finalizes again.') }}</flux:callout.text></flux:callout>@endif
    </div>
    <flux:error name="scorecard" />
    @foreach ($this->scorecard->entries as $entry)
        <flux:card wire:key="scorecard-entry-{{ $entry->id }}" class="space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading level="2">{{ $entry->user?->name ?? __('Deleted player') }}</flux:heading>
                <flux:badge>{{ $this->results[$entry->id]['total'] === null ? __('Awaiting complete entry') : __('Total: :score', ['score' => $this->results[$entry->id]['total']]) }}</flux:badge>
                @if ($this->results[$entry->id]['winner'])<flux:badge color="green">{{ $this->scorecard->finalized_at ? __('Winner') : __('Projected winner') }}</flux:badge>@endif
            </div>
            @if ($editingEntryId === $entry->id)
                <form wire:submit="saveEntry" class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        @foreach ($this->inputs as $index => $input)
                            <flux:input wire:model="scores.{{ $index }}" type="number" :step="$input['integer'] ? '1' : '0.01'" :label="$input['label']" :description="$input['category'].($input['integer'] ? __(' · count') : __(' · points'))" wire:key="input-category-{{ $entry->id }}-{{ $index }}" />
                        @endforeach
                    </div>
                    @if ($this->scorecard->definition['tieLabel'] !== '')<flux:input wire:model="tieValue" type="number" min="0" step="1" :label="$this->scorecard->definition['tieLabel']" :description="__('Count only; not added to the total.')" />@endif
                    <flux:error name="scores" /><flux:error name="scores.*" />
                    <div class="flex flex-wrap gap-3"><flux:button type="submit" variant="primary">{{ __('Save scoring inputs') }}</flux:button><flux:button type="button" wire:click="discard">{{ __('Discard changes') }}</flux:button></div>
                </form>
            @else
                <div class="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                    @foreach ($this->scorecard->definition['categories'] as $index => $label)
                        <flux:text wire:key="category-value-{{ $entry->id }}-{{ $index }}" class="break-words">{{ $label }}: {{ $entry->scores[$index] ?? '—' }}</flux:text>
                    @endforeach
                </div>
                @if (isset($this->scorecard->definition['rules']) && $entry->inputs !== null)<div class="grid gap-2 sm:grid-cols-2">@foreach ($this->inputs as $index => $input)<flux:text wire:key="saved-input-{{ $entry->id }}-{{ $index }}">{{ $input['label'] }}: {{ $entry->inputs[$index] ?? '—' }}</flux:text>@endforeach</div>@endif
                @if ($this->scorecard->definition['tieLabel'] !== '')<flux:text>{{ $this->scorecard->definition['tieLabel'] }}: {{ $entry->tie_value ?? '—' }}</flux:text>@endif
                @can('enterScores', $this->scorecard)
                    @if ($entry->user_id === auth()->id() || $this->scorecard->gameNight->host_id === auth()->id())<flux:button wire:click="editEntry({{ $entry->id }})" :aria-label="__('Enter scores for :name', ['name' => $entry->user?->name ?? __('Deleted player')])">{{ __('Enter / correct scores') }}</flux:button>@endif
                @endcan
            @endif
        </flux:card>
    @endforeach
    @can('manage', $this->scorecard)
        <flux:card class="space-y-3">
            @if ($this->scorecard->finalized_at)
                <flux:button wire:click="reopen">{{ __('Reopen for corrections') }}</flux:button>
            @else
                <flux:text>{{ __('Review all saved entries before finalizing. Only finalized results appear in play history and standings.') }}</flux:text>
                <flux:button wire:click="finalize" variant="primary">{{ __('Finalize and record play') }}</flux:button>
                <flux:button wire:click="refreshCard">{{ __('Refresh saved scores') }}</flux:button>
            @endif
        </flux:card>
    @endcan
</section>
