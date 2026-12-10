<?php

use App\Actions\GameNightAttendance;
use App\Actions\ManageGameNightFood;
use App\Models\GameNight;
use App\Models\GameNightFoodItem;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public int $gameNightId;
    #[Locked]
    public ?int $editingItemId = null;
    public string $foodName = '';
    public string $foodNotes = '';
    public string $editName = '';
    public string $editNotes = '';
    public string $addMode = 'bringing';

    public function mount(GameNight $gameNight, GameNightAttendance $attendance): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
        $attendance->reconcile($gameNight);
        $this->addMode = $gameNight->host_id === Auth::id() ? 'request' : 'bringing';
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $event = GameNight::query()->findOrFail($this->gameNightId);
        $this->authorize('view', $event);

        return $event;
    }

    /** @return Collection<int, GameNightFoodItem> */
    #[Computed]
    public function items(): Collection
    {
        return $this->gameNight->foodItems()->with(['author', 'claimant'])->orderBy('id')->get();
    }

    public function add(ManageGameNightFood $food): void
    {
        $this->validate(['addMode' => ['required', 'in:request,bringing']]);
        $food->create($this->gameNight, Auth::user(), $this->foodName, $this->foodNotes, claim: $this->addMode === 'bringing');
        $this->reset('foodName', 'foodNotes');
        unset($this->items);
        Flux::toast(variant: 'success', text: __('Food item added.'));
    }

    public function edit(int $itemId): void
    {
        $item = $this->gameNight->foodItems()->findOrFail($itemId);
        $this->authorize('update', $item);
        $this->editingItemId = $item->id;
        $this->editName = $item->name;
        $this->editNotes = $item->notes ?? '';
        $this->resetValidation(['editName', 'editNotes']);
    }

    public function save(ManageGameNightFood $food): void
    {
        abort_if($this->editingItemId === null, 404);
        $food->update($this->gameNight, Auth::user(), $this->editingItemId, $this->editName, $this->editNotes);
        $this->cancelEdit();
        unset($this->items);
        Flux::toast(variant: 'success', text: __('Food item updated.'));
    }

    public function cancelEdit(): void
    {
        $this->reset('editingItemId', 'editName', 'editNotes');
        $this->resetValidation(['editName', 'editNotes']);
    }

    public function claim(int $itemId, ManageGameNightFood $food): void
    {
        $food->claim($this->gameNight, Auth::user(), $itemId);
        $this->resetValidation('food');
        unset($this->items);
        Flux::toast(variant: 'success', text: __('You are bringing this item.'));
    }

    public function release(int $itemId, ManageGameNightFood $food): void
    {
        $food->release($this->gameNight, Auth::user(), $itemId);
        unset($this->items);
        Flux::toast(text: __('Item released for someone else to bring.'));
    }

    public function remove(int $itemId, ManageGameNightFood $food): void
    {
        $food->delete($this->gameNight, Auth::user(), $itemId);
        if ($this->editingItemId === $itemId) {
            $this->cancelEdit();
        }
        unset($this->items);
        Flux::toast(text: __('Food item removed.'));
    }

    #[On('game-night-updated')]
    #[On('game-night-attendance-updated')]
    public function refreshFood(GameNightAttendance $attendance): void
    {
        $attendance->reconcile($this->gameNight);
        unset($this->gameNight, $this->items);
    }
}; ?>

<flux:card wire:poll.30s="refreshFood" class="space-y-5">
    <div>
        <flux:heading size="lg" level="2">{{ __('Food & snacks') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Coordinate what to bring for this date. Confirm your RSVP to claim an item.') }}</flux:text>
    </div>
    <flux:error name="food" />

    <div class="space-y-5">
        @forelse ($this->items as $item)
            <div wire:key="food-{{ $item->id }}" class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                @if ($editingItemId === $item->id)
                    <form wire:submit="save" class="space-y-3">
                        <flux:input wire:model="editName" :label="__('Item name')" maxlength="100" required />
                        <flux:textarea wire:model="editNotes" :label="__('Details (optional)')" maxlength="500" rows="2" />
                        <div class="flex flex-wrap gap-2">
                            <flux:button type="submit" variant="primary" size="sm">{{ __('Save item') }}</flux:button>
                            <flux:button wire:click="cancelEdit" size="sm">{{ __('Discard changes') }}</flux:button>
                        </div>
                    </form>
                @else
                    <flux:heading class="break-words">{{ $item->name }}</flux:heading>
                    @if ($item->notes)<flux:text class="whitespace-pre-line break-words">{{ $item->notes }}</flux:text>@endif
                    <flux:text size="sm">{{ $item->claimant ? __(':name is bringing this', ['name' => $item->claimant->name]) : __('Needs a volunteer') }}</flux:text>
                    <div class="flex flex-wrap gap-2">
                        @if ($item->claimed_by_id === null)
                            @can('contributeFood', $this->gameNight)
                                <flux:button size="sm" wire:click="claim({{ $item->id }})" :aria-label="__('Bring :item', ['item' => $item->name])">{{ __('I will bring this') }}</flux:button>
                            @endcan
                        @else
                            @can('release', $item)
                                <flux:button size="sm" wire:click="release({{ $item->id }})" :aria-label="__('Release :item', ['item' => $item->name])">{{ __('Release claim') }}</flux:button>
                            @endcan
                        @endif
                        @can('update', $item)
                            <flux:button size="sm" variant="ghost" wire:click="edit({{ $item->id }})" :aria-label="__('Edit :item', ['item' => $item->name])">{{ __('Edit') }}</flux:button>
                        @endcan
                        @can('delete', $item)
                            <flux:button size="sm" variant="ghost" wire:click="remove({{ $item->id }})" wire:confirm="{{ __('Remove this food item?') }}" :aria-label="__('Remove :item', ['item' => $item->name])">{{ __('Remove') }}</flux:button>
                        @endcan
                    </div>
                @endif
            </div>
        @empty
            <flux:text>{{ __('No food plans yet. The host can request items, or attendees can add what they are bringing.') }}</flux:text>
        @endforelse
    </div>

    @can('contributeFood', $this->gameNight)
        <form wire:submit="add" class="space-y-4 border-t border-zinc-200 pt-5 dark:border-zinc-700">
            <flux:heading level="3">{{ __('Add an item') }}</flux:heading>
            @if ($this->gameNight->host_id === auth()->id())
                <flux:select wire:model="addMode" :label="__('Add as')">
                    <flux:select.option value="request">{{ __('Request a volunteer') }}</flux:select.option>
                    <flux:select.option value="bringing">{{ __('I am bringing this') }}</flux:select.option>
                </flux:select>
            @endif
            <flux:input wire:model="foodName" :label="__('Food or drink')" placeholder="{{ __('Drinks, chips, dessert…') }}" maxlength="100" required />
            <flux:textarea wire:model="foodNotes" :label="__('Details (optional)')" placeholder="{{ __('Enough for six people, dietary preferences, etc.') }}" maxlength="500" rows="2" />
            <flux:button type="submit" variant="primary">{{ __('Add food item') }}</flux:button>
        </form>
    @else
        <flux:text>{{ $this->gameNight->canceled_at || $this->gameNight->starts_at->isPast() ? __('Food plans are read-only for canceled or past game nights.') : __('Only the host and confirmed attendees can sign up to bring food.') }}</flux:text>
    @endcan
</flux:card>
