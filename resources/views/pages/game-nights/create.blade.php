<?php

use App\Actions\GameNightSchedule;
use App\Livewire\Forms\GameNightForm;
use App\Models\GameNight;
use App\Models\Group;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Plan a game night')] class extends Component {
    #[Locked]
    public int $groupId;

    public GameNightForm $form;

    /** @var list<string> */
    public array $previewDates = [];

    public function mount(Group $group): void
    {
        $this->authorize('create', [GameNight::class, $group]);
        $this->groupId = $group->id;
    }

    #[Computed]
    public function group(): Group
    {
        $group = Group::query()->findOrFail($this->groupId);
        $this->authorize('create', [GameNight::class, $group]);

        return $group;
    }

    #[Computed]
    public function repeatLabel(): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->form->date)) {
            return __('Choose the first date to set the repeating weekday.');
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $this->form->date, 'UTC');
            if (! $date || $date->toDateString() !== $this->form->date) {
                return __('Choose a valid first date.');
            }
            if ($this->form->frequency === 'weekly') {
                return __('Every :day', ['day' => $date->format('l')]);
            }
            $ordinals = [__('first'), __('second'), __('third'), __('fourth'), __('fifth')];

            return __('Every :ordinal :day of the month', ['ordinal' => $ordinals[intdiv($date->day - 1, 7)], 'day' => $date->format('l')]);
        } catch (Throwable) {
            return __('Choose a valid first date.');
        }
    }

    public function updated(string $property): void
    {
        $this->previewDates = [];
    }

    public function preview(GameNightSchedule $schedule): void
    {
        $this->authorize('create', [GameNight::class, $this->group]);
        $this->previewDates = $schedule->dates($this->form->data());
    }

    public function save(GameNightSchedule $schedule): void
    {
        $group = $this->group;
        $gameNight = $schedule->create($group, Auth::user(), $this->form->data());

        $this->redirectRoute('game-nights.show', ['gameNight' => $gameNight], navigate: true);
    }
}; ?>

<section class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('groups.show', $this->group)" wire:navigate>{{ $this->group->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Plan a game night') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>
    <div>
        <flux:heading size="xl" level="1">{{ __('Put game night on the calendar') }}</flux:heading>
        <flux:text class="mt-2">{{ __('Plan one evening or a whole series for :group.', ['group' => $this->group->name]) }}</flux:text>
    </div>

    <flux:callout color="teal"><flux:callout.text>{{ __('Repeating this game night copies the selected games and manual game names to every date. You can edit or remove games on each date before it starts.') }}</flux:callout.text></flux:callout>
    <form wire:submit="save" class="space-y-6">
        <flux:card><x-game-night-fields :timezone="$form->timezone" :group-id="$this->groupId" /></flux:card>
        <flux:card class="space-y-5">
            <flux:heading size="lg" level="2">{{ __('Repeating schedule') }}</flux:heading>
            <flux:select wire:model.live="form.frequency" :label="__('Repeat')">
                <flux:select.option value="none">{{ __('Does not repeat') }}</flux:select.option>
                <flux:select.option value="weekly">{{ __('Weekly on the same weekday') }}</flux:select.option>
                <flux:select.option value="monthly">{{ __('Monthly on the same ordinal weekday') }}</flux:select.option>
            </flux:select>
            @if ($form->frequency !== 'none')
                <flux:text>{{ $this->repeatLabel }}</flux:text>
                <flux:date-picker wire:model="form.repeatUntil" :label="__('Repeat through (inclusive)')" selectable-header />
                <flux:text>{{ __('Choose up to two years. Each date can be edited or canceled separately. Fifth-weekday schedules skip months without that weekday.') }}</flux:text>
                <flux:button type="button" wire:click="preview">{{ __('Preview dates') }}</flux:button>
            @endif
            @if ($previewDates)
                <div class="space-y-3">
                    <flux:heading>{{ trans_choice(':count game night|:count game nights', count($previewDates)) }}</flux:heading>
                    <div class="grid gap-2 sm:grid-cols-3">
                        @foreach ($previewDates as $date)
                            <flux:text wire:key="preview-{{ $date }}">{{ CarbonImmutable::parse($date)->format('D, M j, Y') }}</flux:text>
                        @endforeach
                    </div>
                </div>
            @endif
        </flux:card>
        <div class="flex flex-wrap gap-3">
            <flux:button type="submit" variant="primary">{{ $form->frequency === 'none' ? __('Create game night') : __('Create repeating schedule') }}</flux:button>
            <flux:button :href="route('groups.show', $this->group)" wire:navigate>{{ __('Back to group') }}</flux:button>
        </div>
        <flux:text>{{ __('Dates are visible to your group. After creating the schedule, invite your group so everyone can choose their dates.') }}</flux:text>
    </form>
</section>
