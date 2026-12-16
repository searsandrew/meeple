<?php

use App\Actions\AdministerGameNights;
use App\Models\GameNight;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public string $search = '';
    public string $reason = '';
    #[Locked]
    public ?int $selectedNightId = null;

    public function boot(): void { Gate::authorize('administer-support'); }
    public function updatedSearch(): void { $this->resetPage(); }

    #[Computed]
    public function nights(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $search = mb_substr(trim($this->search), 0, 100);
        return GameNight::query()->with(['group', 'host'])->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('title', 'like', '%'.$search.'%')
            ->orWhereHas('group', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orWhereHas('host', fn ($query) => $query->where('email', 'like', '%'.$search.'%')->orWhere('player_code', strtoupper($search)))))
            ->orderByDesc('starts_at')->orderByDesc('id')->paginate(12);
    }

    #[Computed]
    public function selectedNight(): ?GameNight
    {
        return $this->selectedNightId === null ? null : GameNight::query()->with(['group', 'host', 'selectedGames'])->find($this->selectedNightId);
    }

    public function selectNight(int $id): void
    {
        $this->selectedNightId = GameNight::query()->findOrFail($id)->id;
        $this->reason = '';
        $this->resetValidation();
        unset($this->selectedNight);
    }

    public function execute(string $operation, AdministerGameNights $admin): void
    {
        abort_if($this->selectedNightId === null, 404);
        $admin->run(Auth::user(), $this->selectedNightId, $operation, $this->reason);
        $this->reason = '';
        unset($this->selectedNight, $this->nights);
        $this->dispatch('game-night-admin-changed');
        Flux::toast(variant: 'success', text: $operation === 'remove' ? __('Game night removed from normal views. Its record and audit history are retained.') : __('Game editing setting updated.'));
    }
}; ?>

<section class="space-y-5">
    <div><flux:heading size="lg" level="2">{{ __('Game-night support') }}</flux:heading><flux:text class="mt-2">{{ __('Find a night by title, group, host email, or host player code. Commands affect this date only, including dates in a repeating schedule.') }}</flux:text></div>
    <flux:input wire:model.live.debounce.400ms="search" :label="__('Find game nights')" type="search" maxlength="100" />
    <div class="grid items-start gap-4 lg:grid-cols-2">
        <div class="space-y-2">@forelse ($this->nights as $night)<button type="button" wire:key="admin-night-{{ $night->id }}" wire:click="selectNight({{ $night->id }})" class="flex min-h-16 w-full flex-col gap-1 rounded-xl border border-zinc-200 bg-white p-4 text-left hover:border-teal-600 dark:border-zinc-700 dark:bg-zinc-900"><span class="break-words font-semibold">{{ $night->title }}</span><span class="break-words text-xs text-zinc-600 dark:text-zinc-300">{{ $night->group->name }} · {{ $night->host->name }}</span><span class="text-xs">{{ $night->starts_at->timezone($night->timezone)->format('M j, Y · g:i A T') }} · {{ $night->canceled_at ? __('Canceled') : __('Scheduled') }}</span></button>@empty<flux:text>{{ __('No matching game nights.') }}</flux:text>@endforelse<flux:pagination :paginator="$this->nights" /></div>
        @if ($night = $this->selectedNight)
            <flux:card class="space-y-4 lg:sticky lg:top-24">
                <div><flux:heading level="3" class="break-words">{{ $night->title }}</flux:heading><flux:text size="sm">{{ $night->group->name }} · {{ __('Host: :name', ['name' => $night->host->name]) }}</flux:text></div>
                <p class="whitespace-pre-line break-words text-sm">{{ $night->gameNames() ?: __('No planned games') }}</p>
                <flux:callout color="amber"><flux:callout.text>{{ __('Unlocking lets the host change planned games after the start time, without unlocking other event details. Games used by score sheets or recorded plays stay protected. Existing scores and results are never rewritten.') }}</flux:callout.text></flux:callout>
                <flux:textarea wire:model="reason" :label="__('Audit reason (required)')" rows="3" maxlength="500" />
                <flux:error name="reason" /><flux:error name="nightOperation" />
                <div class="flex flex-wrap gap-2">@unless ($night->canceled_at)<flux:button wire:click="execute('{{ $night->games_editing_unlocked ? 'relock' : 'unlock' }}')">{{ $night->games_editing_unlocked ? __('Lock game editing') : __('Allow game edits after start') }}</flux:button>@endunless<flux:button variant="danger" wire:click="execute('remove')" wire:confirm="{{ __('Remove this game night from calendars, group pages, and play history? This date and its linked records will be retained internally for audit purposes. Other dates in the series are unchanged.') }}">{{ __('Remove game night') }}</flux:button></div>
                <flux:text size="sm">{{ __('Every command records who acted, when, why, and which game night was affected.') }}</flux:text>
            </flux:card>
        @else<flux:card><flux:text>{{ __('Select a game night to see support commands.') }}</flux:text></flux:card>@endif
    </div>
</section>
