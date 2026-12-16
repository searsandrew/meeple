<?php

use App\Actions\GameNightSchedule;
use App\Livewire\Forms\GameNightForm;
use App\Models\GameNight;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit game night')] class extends Component {
    #[Locked]
    public int $gameNightId;

    public GameNightForm $form;
    public string $scope = 'single';

    public function mount(GameNight $gameNight): void
    {
        $this->authorize('update', $gameNight);
        $this->gameNightId = $gameNight->id;
        $this->form->setGameNight($gameNight);
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $gameNight = GameNight::query()->with('group')->findOrFail($this->gameNightId);
        $this->authorize('update', $gameNight);

        return $gameNight;
    }

    public function save(GameNightSchedule $schedule): void
    {
        $gameNight = $this->gameNight;
        $this->form->frequency = 'none';
        $schedule->update($gameNight, Auth::user(), $this->form->data(), $this->scope);

        $this->redirectRoute('game-nights.show', ['gameNight' => $gameNight], navigate: true);
    }
}; ?>

<section class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('game-nights.show', $this->gameNight)" wire:navigate>{{ $this->gameNight->title }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Edit') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>
    <flux:heading size="xl" level="1">{{ __('Edit game night') }}</flux:heading>
    <form wire:submit="save" class="space-y-6">
        @if ($this->gameNight->series_id)
            <flux:select wire:model.live="scope" :label="__('Apply changes to')">
                <flux:select.option value="single">{{ __('Only this date') }}</flux:select.option>
                <flux:select.option value="future">{{ __('This and future dates in the series') }}</flux:select.option>
            </flux:select>
        @endif
        <flux:card><x-game-night-fields :timezone="$form->timezone" :group-id="$this->gameNight->group_id" :game-night-id="$this->gameNightId" :future="$scope === 'future'" /></flux:card>
        <flux:error name="scope" />
        <div class="flex gap-3">
            <flux:button type="submit" variant="primary">{{ __('Save changes') }}</flux:button>
            <flux:button :href="route('game-nights.show', $this->gameNight)" wire:navigate>{{ __('Discard changes') }}</flux:button>
        </div>
    </form>
</section>
