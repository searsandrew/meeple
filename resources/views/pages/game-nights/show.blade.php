<?php

use App\Actions\GameNightSchedule;
use App\Models\GameNight;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Game night')] class extends Component {
    #[Locked]
    public int $gameNightId;
    public string $scope = 'single';

    public function mount(GameNight $gameNight): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $gameNight = GameNight::query()->with(['group', 'host', 'series', 'selectedGames'])->findOrFail($this->gameNightId);
        $this->authorize('view', $gameNight);

        return $gameNight;
    }

    /** @return Collection<int, GameNight> */
    #[Computed]
    public function seriesDates(): Collection
    {
        $gameNight = $this->gameNight;

        return $gameNight->series_id
            ? GameNight::query()->where('series_id', $gameNight->series_id)->orderBy('scheduled_date')->get()
            : new Collection;
    }

    public function cancel(GameNightSchedule $schedule): void
    {
        $schedule->cancel($this->gameNight, Auth::user(), $this->scope);
        unset($this->gameNight, $this->seriesDates);
        $this->dispatch('game-night-updated');
        Flux::toast(text: __('Game night canceled.'));
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('game-nights.index')" wire:navigate>{{ __('Game nights') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('groups.show', $this->gameNight->group)" wire:navigate>{{ $this->gameNight->group->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $this->gameNight->title }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="space-y-2">
            <flux:heading size="xl" level="1">{{ $this->gameNight->title }}</flux:heading>
            <flux:text>{{ __('Hosted by :name', ['name' => $this->gameNight->host->name]) }}</flux:text>
            @if ($this->gameNight->canceled_at)
                <flux:badge color="red">{{ __('Canceled') }}</flux:badge>
            @elseif ($this->gameNight->is_exception)
                <flux:badge color="amber">{{ __('Customized date') }}</flux:badge>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button :href="route('game-nights.calendar', $this->gameNight)">{{ __('Save to calendar') }}</flux:button>
            @can('update', $this->gameNight)
                <flux:button :href="route('game-nights.edit', $this->gameNight)" wire:navigate>{{ __('Edit game night') }}</flux:button>
            @endcan
        </div>
    </div>
    @if ($this->gameNight->canceled_at)
        <flux:callout color="red"><flux:callout.text>{{ __('This game night has been canceled. Other dates remain scheduled unless they are also marked canceled.') }}</flux:callout.text></flux:callout>
    @endif
    <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
        <flux:card class="space-y-5 lg:col-span-2">
            <div>
                <flux:heading>{{ __('When') }}</flux:heading>
                <flux:text>{{ $this->gameNight->starts_at->setTimezone($this->gameNight->timezone)->format('l, F j, Y · g:i A') }}</flux:text>
                <flux:text>{{ __('Until') }} {{ $this->gameNight->ends_at->setTimezone($this->gameNight->timezone)->format('D, M j · g:i A') }} · {{ $this->gameNight->timezone }}</flux:text>
            </div>
            <div>
                <flux:heading>{{ __('Where') }}</flux:heading>
                <flux:text class="break-words">{{ $this->gameNight->location }}</flux:text>
            </div>
            @if ($this->gameNight->games || $this->gameNight->selectedGames->isNotEmpty())
                <div>
                    <flux:heading>{{ __('Games on the table') }}</flux:heading>
                    @if ($this->gameNight->games)
                        <flux:text class="whitespace-pre-line break-words">{{ $this->gameNight->games }}</flux:text>
                    @endif
                    <div class="mt-3 space-y-4">
                        @foreach ($this->gameNight->selectedGames as $game)
                            <div wire:key="game-details-{{ $game->id }}" class="flex items-start gap-4">
                                @if ($game->thumbnail_url)
                                    <img src="{{ $game->thumbnail_url }}" alt="{{ __('Cover of :game', ['game' => $game->name]) }}" loading="lazy" referrerpolicy="no-referrer" class="h-20 w-20 shrink-0 rounded-lg object-contain" />
                                @endif
                                <div class="min-w-0 space-y-1">
                                    <flux:link :href="$game->bggUrl()" target="_blank" rel="noopener noreferrer" class="break-words">{{ $game->name }}</flux:link>
                                    @if ($game->year_published)
                                        <flux:text>{{ $game->year_published }}</flux:text>
                                    @endif
                                    @if ($game->min_players && $game->max_players)
                                        <flux:text>{{ __(':min–:max players', ['min' => $game->min_players, 'max' => $game->max_players]) }}</flux:text>
                                    @endif
                                    @if ($game->playing_time)
                                        <flux:text>{{ __('About :minutes minutes', ['minutes' => $game->playing_time]) }}</flux:text>
                                    @endif
                                    <flux:text size="sm">{{ __('Game details from BoardGameGeek') }}</flux:text>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    @if ($this->gameNight->selectedGames->isNotEmpty())
                        <x-bgg-attribution class="mt-3" />
                    @endif
                </div>
            @endif
            @if ($this->gameNight->description)
                <div>
                    <flux:heading>{{ __('About this game night') }}</flux:heading>
                    <flux:text class="whitespace-pre-line break-words">{{ $this->gameNight->description }}</flux:text>
                </div>
            @endif
        </flux:card>
        @can('update', $this->gameNight)
            <flux:card class="space-y-4">
                <flux:heading level="2">{{ __('Cancel game night') }}</flux:heading>
                <flux:text>{{ __('Canceled dates stay on the schedule with a clear label.') }}</flux:text>
                @if ($this->gameNight->series_id)
                    <flux:select wire:model="scope" :label="__('Cancel')">
                        <flux:select.option value="single">{{ __('Only this date') }}</flux:select.option>
                        <flux:select.option value="future">{{ __('This and future dates') }}</flux:select.option>
                    </flux:select>
                    <flux:text>{{ __('Canceling future dates also cancels customized future occurrences in this series.') }}</flux:text>
                @endif
                <flux:error name="scope" />
                <flux:button wire:click="cancel" wire:confirm="{{ __('Cancel the selected game night dates?') }}" variant="danger" class="w-full">{{ __('Cancel selected dates') }}</flux:button>
            </flux:card>
        @endcan
    </div>
    <livewire:game-night-scorecards :game-night="$this->gameNight" :key="'scorecards-'.$this->gameNightId" />
    <livewire:game-night-plays :game-night="$this->gameNight" :key="'plays-'.$this->gameNightId" />
    <livewire:game-night-attendance :game-night="$this->gameNight" :key="'attendance-'.$this->gameNightId" />

    <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
        <div class="min-w-0 lg:col-span-2">
            <livewire:game-night-discussion :game-night="$this->gameNight" :key="'discussion-'.$this->gameNightId" />
        </div>
        <div class="min-w-0">
            <livewire:game-night-food :game-night="$this->gameNight" :key="'food-'.$this->gameNightId" />
        </div>
    </div>

    @if ($this->gameNight->series_id)
        <flux:card class="space-y-4">
            <flux:heading size="lg" level="2">{{ __('Dates in this series') }}</flux:heading>
            <flux:text>{{ __('Open any occurrence to edit or cancel that date independently.') }}</flux:text>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->seriesDates as $occurrence)
                    <div wire:key="series-date-{{ $occurrence->id }}" class="flex flex-wrap items-center gap-2">
                        <flux:link :href="route('game-nights.show', $occurrence)" wire:navigate>{{ $occurrence->starts_at->setTimezone($occurrence->timezone)->format('M j, Y · g:i A') }}</flux:link>
                        @if ($occurrence->canceled_at)
                            <flux:badge size="sm" color="red">{{ __('Canceled') }}</flux:badge>
                        @elseif ($occurrence->is_exception)
                            <flux:badge size="sm">{{ __('Customized') }}</flux:badge>
                        @endif
                    </div>
                @endforeach
            </div>
        </flux:card>
    @endif
</section>
