<?php

use App\Actions\ManagePlannedGames;
use App\Models\GameNight;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public int $gameNightId;
    public bool $editing = false;
    /** @var list<int> */
    public array $gameIds = [];
    public string $games = '';

    public function mount(GameNight $gameNight): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $event = GameNight::query()->with('selectedGames')->findOrFail($this->gameNightId);
        $this->authorize('view', $event);
        return $event;
    }

    public function beginEditing(): void
    {
        $this->authorize('editGames', $this->gameNight);
        $this->gameIds = $this->gameNight->selectedGames->modelKeys();
        $this->games = $this->gameNight->games ?? '';
        $this->editing = true;
        $this->resetValidation();
    }

    public function save(ManagePlannedGames $games): void
    {
        $games->save($this->gameNight, Auth::user(), $this->gameIds, $this->games);
        $this->editing = false;
        unset($this->gameNight);
        $this->dispatch('planned-games-updated');
        Flux::toast(variant: 'success', text: __('Games updated for this date.'));
    }
}; ?>

<section class="space-y-4 rounded-2xl border border-teal-900/10 p-4 dark:border-zinc-700" aria-label="{{ __('Edit planned games') }}">
    <div class="flex flex-wrap items-center justify-between gap-3"><flux:heading level="2">{{ __('Games for this date') }}</flux:heading>@can('editGames', $this->gameNight)@unless ($editing)<flux:button wire:click="beginEditing" icon="pencil-square">{{ __('Edit games') }}</flux:button>@endunless @endcan</div>
    @if ($editing)
        <form wire:submit="save" class="space-y-4">
            <flux:text size="sm">{{ __('Changes apply only to this date. Games already used by a score sheet or play record cannot be removed. Removing a game from this night does not remove it from your collection.') }}</flux:text>
            <livewire:game-picker wire:model.live="gameIds" :group-id="$this->gameNight->group_id" :game-night-id="$gameNightId" :key="'event-games-'.$gameNightId" />
            <flux:textarea wire:model="games" :label="__('Other games / manual names')" rows="3" maxlength="2000" />
            <flux:error name="gameIds" /><flux:error name="gameIds.*" /><flux:error name="games" />
            <div class="flex flex-wrap gap-2"><flux:button type="submit" variant="primary">{{ __('Save games') }}</flux:button><flux:button type="button" wire:click="$set('editing', false)">{{ __('Discard changes') }}</flux:button></div>
        </form>
    @else
        <div class="flex flex-wrap gap-2">@foreach ($this->gameNight->selectedGames as $game)<flux:badge wire:key="event-game-{{ $game->id }}" class="max-w-full whitespace-normal! break-words">{{ $game->name }}</flux:badge>@endforeach</div>
        @if ($this->gameNight->games)<p class="whitespace-pre-line break-words text-sm">{{ $this->gameNight->games }}</p>@endif
        <flux:text size="sm">{{ $this->gameNight->starts_at->isFuture() ? __('The host can add, replace, or remove games before this night starts.') : ($this->gameNight->games_editing_unlocked ? __('Support has reopened planned-game editing for the host. Scored games remain protected.') : __('Planned games are locked after the start time. Ask support if a correction is needed.')) }}</flux:text>
    @endif
</section>
