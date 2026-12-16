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
    public string $activeTab = 'plan';

    public function mount(GameNight $gameNight): void
    {
        $this->authorize('view', $gameNight);
        $this->gameNightId = $gameNight->id;
        $this->activeTab = $gameNight->starts_at->lte(now()) && $gameNight->canceled_at === null ? 'results' : 'plan';
    }

    #[Computed]
    public function gameNight(): GameNight
    {
        $gameNight = GameNight::query()->with(['group', 'host', 'series', 'selectedGames'])->withExists(['plays', 'scorecards'])->findOrFail($this->gameNightId);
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

<section class="mx-auto flex w-full max-w-6xl flex-col gap-6 sm:gap-8" wire:poll.60s>
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('game-nights.index')" wire:navigate>{{ __('Game nights') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('groups.show', $this->gameNight->group)" wire:navigate class="truncate">{{ $this->gameNight->group->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>
    <header class="flex flex-col justify-between gap-5 sm:flex-row sm:items-center">
        <div class="flex min-w-0 items-start gap-4 sm:gap-5">
            <div class="flex w-16 shrink-0 flex-col items-center overflow-hidden rounded-2xl border border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/40" aria-hidden="true">
                <span class="w-full bg-amber-100 py-1 text-center text-xs font-semibold uppercase tracking-widest text-amber-900 dark:bg-amber-900/60 dark:text-amber-100">{{ $this->gameNight->starts_at->setTimezone($this->gameNight->timezone)->format('M') }}</span>
                <span class="py-2 text-3xl font-semibold tracking-tight text-amber-950 dark:text-amber-50">{{ $this->gameNight->starts_at->setTimezone($this->gameNight->timezone)->format('j') }}</span>
            </div>
            <div class="min-w-0 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <flux:text class="text-xs! font-semibold! uppercase tracking-widest">{{ __('Game night') }}</flux:text>
                    <flux:badge size="sm" :color="$this->gameNight->open_to_group ? 'teal' : 'zinc'">{{ $this->gameNight->open_to_group ? __('Open to group') : __('Invite only') }}</flux:badge>
                    @if ($this->gameNight->canceled_at)<flux:badge size="sm" color="red">{{ __('Canceled') }}</flux:badge>
                    @elseif ($this->gameNight->is_exception)<flux:badge size="sm" color="amber">{{ __('Customized date') }}</flux:badge>
                    @elseif ($this->gameNight->series_id)<flux:badge size="sm">{{ __('Repeating night') }}</flux:badge>@endif
                </div>
                <flux:heading level="1" class="break-words text-3xl! font-semibold! tracking-tight sm:text-4xl!">{{ $this->gameNight->title }}</flux:heading>
                <flux:text>{{ __('Hosted by :name', ['name' => $this->gameNight->host->name]) }}</flux:text>
            </div>
        </div>
        <flux:button :href="route('game-nights.calendar', $this->gameNight)" class="hidden! shrink-0 self-start sm:inline-flex!">{{ __('Save to calendar') }}</flux:button>
    </header>
    @if ($this->gameNight->canceled_at)
        <flux:callout color="red"><flux:callout.heading>{{ __('This date is canceled') }}</flux:callout.heading><flux:callout.text>{{ __('This game night has been canceled. Other dates remain scheduled unless they are also marked canceled.') }}</flux:callout.text></flux:callout>
    @endif
    <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3 lg:gap-8">
        <flux:card class="space-y-4 p-4! sm:space-y-5 sm:p-6! lg:col-span-2">
            <div class="grid gap-4 sm:grid-cols-2 sm:gap-5">
                <div class="space-y-2">
                    <div class="flex items-center justify-between gap-3"><flux:heading level="2">{{ __('When') }}</flux:heading><flux:button size="sm" :href="route('game-nights.calendar', $this->gameNight)" class="sm:hidden!" :aria-label="__('Save to calendar')">{{ __('Calendar') }}</flux:button></div>
                    <p class="text-base font-medium text-zinc-900 dark:text-white">{{ $this->gameNight->starts_at->setTimezone($this->gameNight->timezone)->format('l, F j, Y') }}</p>
                    <flux:text>{{ $this->gameNight->starts_at->setTimezone($this->gameNight->timezone)->format('g:i A T') }} – {{ $this->gameNight->ends_at->setTimezone($this->gameNight->timezone)->format($this->gameNight->starts_at->setTimezone($this->gameNight->timezone)->isSameDay($this->gameNight->ends_at->setTimezone($this->gameNight->timezone)) ? 'g:i A T' : 'D, M j · g:i A T') }}</flux:text>
                    <flux:text size="sm">{{ $this->gameNight->timezone }}</flux:text>
                </div>
                <div class="space-y-2">
                    <flux:heading level="2">{{ __('Where') }}</flux:heading>
                    <p class="break-words text-base font-medium text-zinc-900 dark:text-white">{{ $this->gameNight->location }}</p>
                    <flux:link :href="route('groups.show', $this->gameNight->group)" wire:navigate class="hidden! sm:inline!">{{ $this->gameNight->group->name }}</flux:link>
                </div>
            </div>
            @if ($this->gameNight->games || $this->gameNight->selectedGames->isNotEmpty())
                <flux:separator class="hidden! sm:block!" />
                <div class="hidden space-y-2 sm:block"><flux:heading level="2">{{ __('On the table') }}</flux:heading>
                    <div class="flex flex-wrap gap-2">@foreach ($this->gameNight->selectedGames as $game)<flux:badge class="max-w-full whitespace-normal! break-words" wire:key="planned-game-{{ $game->id }}">{{ $game->name }}</flux:badge>@endforeach</div>
                    @if ($this->gameNight->games)<flux:text class="whitespace-pre-line break-words">{{ $this->gameNight->games }}</flux:text>@endif
                </div>
            @endif
        </flux:card>
        <aside class="min-w-0 lg:col-start-3 lg:row-start-1 lg:row-span-3" aria-label="{{ __('Your RSVP and attendees') }}">
            <div class="lg:sticky lg:top-6"><livewire:game-night-attendance :game-night="$this->gameNight" panel="rsvp" :key="'attendance-'.$this->gameNightId" /></div>
        </aside>
        <div class="min-w-0 lg:col-span-2">
            <flux:tab.group wire:model="activeTab">
                <div class="overflow-x-auto"><flux:tabs aria-label="{{ __('Game night sections') }}">
                    @if ($this->gameNight->starts_at->lte(now()) || $this->gameNight->plays_exists || $this->gameNight->scorecards_exists)<flux:tab name="results">{{ __('Scores & plays') }}</flux:tab>@endif
                    <flux:tab name="plan">{{ __('The plan') }}</flux:tab>
                    <flux:tab name="discussion">{{ __('Discussion') }}</flux:tab>
                    <flux:tab name="food">{{ __('Food & snacks') }}</flux:tab>
                    @if ($this->gameNight->series_id)<flux:tab name="dates">{{ __('Other dates') }}</flux:tab>@endif
                </flux:tabs></div>
                <flux:tab.panel name="plan" class="pt-5!">
                    <flux:card class="space-y-6">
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
                                    @if ($game->bgg_id)<flux:link :href="$game->bggUrl()" target="_blank" rel="noopener noreferrer" class="break-words">{{ $game->name }}</flux:link>@else<flux:heading class="break-words">{{ $game->name }}</flux:heading>@endif
                                    @if ($game->year_published)
                                        <flux:text>{{ $game->year_published }}</flux:text>
                                    @endif
                                    @if ($game->min_players && $game->max_players)
                                        <flux:text>{{ __(':min–:max players', ['min' => $game->min_players, 'max' => $game->max_players]) }}</flux:text>
                                    @endif
                                    @if ($game->playing_time)
                                        <flux:text>{{ __('About :minutes minutes', ['minutes' => $game->playing_time]) }}</flux:text>
                                    @endif
                                    <flux:text size="sm">{{ $game->bgg_id ? __('Game details from BoardGameGeek') : __('Added from a player’s library') }}</flux:text>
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
                        @if (! $this->gameNight->games && $this->gameNight->selectedGames->isEmpty() && ! $this->gameNight->description)<flux:heading level="2">{{ __('The plan is coming together') }}</flux:heading><flux:text>{{ __('The host can add games and more details before the night. Use the discussion to suggest what to play.') }}</flux:text>@endif
                    </flux:card>
                </flux:tab.panel>
                <flux:tab.panel name="discussion" class="pt-5!"><livewire:game-night-discussion :game-night="$this->gameNight" :key="'discussion-'.$this->gameNightId" /></flux:tab.panel>
                <flux:tab.panel name="food" class="pt-5!"><livewire:game-night-food :game-night="$this->gameNight" :key="'food-'.$this->gameNightId" /></flux:tab.panel>
                @if ($this->gameNight->starts_at->lte(now()) || $this->gameNight->plays_exists || $this->gameNight->scorecards_exists)
                    <flux:tab.panel name="results" class="space-y-6 pt-5!"><livewire:game-night-scorecards :game-night="$this->gameNight" :key="'scorecards-'.$this->gameNightId" /><livewire:game-night-plays :game-night="$this->gameNight" :key="'plays-'.$this->gameNightId" /></flux:tab.panel>
                @endif
                @if ($this->gameNight->series_id)<flux:tab.panel name="dates" class="pt-5!">
    @if ($this->gameNight->series_id)
        <flux:card class="space-y-4">
            <flux:heading size="lg" level="2">{{ __('Dates in this series') }}</flux:heading>
            <flux:text>{{ __('Each date has its own plan and RSVP. Choose another night in this series.') }}</flux:text>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->seriesDates as $occurrence)
                    <div wire:key="series-date-{{ $occurrence->id }}" class="flex flex-wrap items-center gap-2">
                        <flux:link :href="route('game-nights.show', $occurrence)" wire:navigate>{{ $occurrence->starts_at->setTimezone($occurrence->timezone)->format('M j, Y · g:i A T') }}</flux:link>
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
                </flux:tab.panel>@endif
            </flux:tab.group>
        </div>
        @can('update', $this->gameNight)
            <flux:card id="host-controls" class="space-y-6 border-dashed lg:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div><flux:heading size="lg" level="2">{{ __('Host controls') }}</flux:heading><flux:text class="mt-1">{{ __('Only you can see these controls.') }}</flux:text></div>
                    <flux:button :href="route('game-nights.edit', $this->gameNight)" wire:navigate>{{ __('Edit game night') }}</flux:button>
                </div>
                <livewire:game-night-attendance :game-night="$this->gameNight" panel="manage" :key="'host-attendance-'.$this->gameNightId" />
                <flux:separator />
                <flux:accordion><flux:accordion.item :heading="__('Cancel game night')">
                    <div class="space-y-4">
                        <flux:text>{{ __('Canceled dates stay on the schedule. Invited players will be notified.') }}</flux:text>
                        @if ($this->gameNight->series_id)<flux:select wire:model="scope" :label="__('Cancel')"><flux:select.option value="single">{{ __('Only this date') }}</flux:select.option><flux:select.option value="future">{{ __('This and future dates') }}</flux:select.option></flux:select><flux:text>{{ __('Canceling future dates also cancels customized future occurrences in this series.') }}</flux:text>@endif
                        <flux:error name="scope" />
                        <flux:button wire:click="cancel" wire:confirm="{{ __('Cancel the selected game night dates?') }}" variant="danger">{{ __('Cancel selected dates') }}</flux:button>
                    </div>
                </flux:accordion.item></flux:accordion>
            </flux:card>
        @endcan
    </div>
</section>
