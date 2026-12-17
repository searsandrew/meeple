<?php

use App\Actions\BrowseGameNights;
use App\Models\GameNight;
use App\Models\Group;
use App\Models\RsvpStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Game nights')] class extends Component {
    use WithPagination;

    public string $groupFilter = '';
    public ?string $selectedDate = null;
    public string $calendarTimezone = 'America/Chicago';
    public string $displayMonth = '';
    public bool $upcoming = true;
    protected BrowseGameNights $browse;

    public function boot(BrowseGameNights $browse): void
    {
        $this->browse = $browse;
    }

    public function mount(): void
    {
        $this->displayMonth = now()->timezone($this->calendarTimezone)->format('Y-m');
    }

    public function updated(string $property): void
    {
        if ($this->selectedDate === '') {
            $this->selectedDate = null;
        }
        $validator = Validator::make([
            'selectedDate' => $this->selectedDate,
            'calendarTimezone' => $this->calendarTimezone,
            'groupFilter' => $this->groupFilter,
            'displayMonth' => $this->displayMonth,
        ], [
            'selectedDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2200-01-01'],
            'calendarTimezone' => ['required', 'timezone:all'],
            'groupFilter' => ['nullable', 'integer'],
            'displayMonth' => ['required', 'date_format:Y-m', 'after_or_equal:1900-01-01', 'before:2200-01-01'],
        ]);
        if ($validator->fails()) {
            foreach (['selectedDate', 'calendarTimezone', 'groupFilter', 'displayMonth'] as $field) {
                if ($validator->errors()->has($field)) {
                    $this->reset($field);
                }
            }
            if ($this->displayMonth === '') {
                $this->displayMonth = now()->timezone($this->calendarTimezone)->format('Y-m');
            }
            $this->resetPage();
            throw ValidationException::withMessages($validator->errors()->toArray());
        }
        if ($property === 'selectedDate' && $this->selectedDate !== null) {
            $this->displayMonth = substr($this->selectedDate, 0, 7);
            $this->upcoming = false;
        } elseif ($property === 'displayMonth') {
            $this->selectedDate = null;
            $this->upcoming = false;
        }
        $this->resetPage();
        $this->refreshCalendar();
    }

    public function previousMonth(): void
    {
        $this->moveMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->moveMonth(1);
    }

    protected function moveMonth(int $offset): void
    {
        $month = $this->monthStart->addMonths($offset);
        if ($month->year >= 1900 && $month->year < 2200) {
            $this->displayMonth = $month->format('Y-m');
            $this->showMonth();
        }
    }

    public function currentMonth(): void
    {
        $this->displayMonth = now()->timezone($this->calendarTimezone)->format('Y-m');
        $this->showMonth();
    }

    public function showMonth(): void
    {
        $this->selectedDate = null;
        $this->upcoming = false;
        $this->resetPage();
        $this->resetValidation();
        $this->refreshCalendar();
    }

    public function clearDate(): void
    {
        $this->selectedDate = null;
        $this->upcoming = true;
        $this->resetPage();
        $this->refreshCalendar();
    }

    /** @return Collection<int, Group> */
    #[Computed]
    public function groups(): Collection
    {
        return Group::query()->where(function (Builder $query): void {
            $query->where('owner_id', Auth::id())->orWhereHas('memberships', function (Builder $query): void {
                $query->where('user_id', Auth::id())->whereNotNull('accepted_at');
            });
        })->orderBy('name')->orderBy('id')->get();
    }

    /** @return Builder<GameNight> */
    private function eventsQuery(): Builder
    {
        return $this->browse->query(Auth::user(), $this->groupFilter);
    }

    /** @return LengthAwarePaginator<int, GameNight> */
    #[Computed]
    public function gameNights(): LengthAwarePaginator
    {
        $query = $this->eventsQuery();
        if ($this->selectedDate) {
            $start = CarbonImmutable::parse($this->selectedDate, $this->calendarTimezone)->startOfDay();
            $query->where('starts_at', '>=', $start->utc())->where('starts_at', '<', $start->addDay()->utc());
        } elseif ($this->upcoming) {
            $query->where('starts_at', '>=', now());
        } else {
            $query->where('starts_at', '>=', $this->monthStart->utc())->where('starts_at', '<', $this->monthStart->addMonth()->utc());
        }

        $nights = $query->orderBy('starts_at')->orderBy('id')->paginate(12);
        $nights->getCollection()->load([
            'selectedGames',
            'invitations' => fn ($query) => $query->where(fn ($query) => $query->where('status', RsvpStatus::Going)->orWhere('user_id', Auth::id()))->with('user:id,name,player_code,avatar_revision'),
        ]);

        return $nights;
    }

    #[Computed]
    public function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $this->displayMonth, $this->calendarTimezone);
    }

    /** @return list<CarbonImmutable> */
    #[Computed]
    public function calendarDays(): array
    {
        $start = $this->monthStart->startOfWeek(CarbonInterface::SUNDAY);
        $end = $this->monthStart->endOfMonth()->endOfWeek(CarbonInterface::SATURDAY)->startOfDay();
        $days = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $days[] = $day;
        }

        return $days;
    }

    /** @return Collection<int, GameNight> */
    #[Computed]
    public function monthEvents(): Collection
    {
        $start = $this->monthStart->startOfWeek(CarbonInterface::SUNDAY);
        $end = $this->monthStart->endOfMonth()->endOfWeek(CarbonInterface::SATURDAY)->addDay()->startOfDay();

        return $this->eventsQuery()->where('starts_at', '>=', $start->utc())->where('starts_at', '<', $end->utc())
            ->orderBy('starts_at')->orderBy('id')->get();
    }

    #[Computed]
    public function eventsByDay(): \Illuminate\Support\Collection
    {
        return $this->monthEvents->groupBy(fn (GameNight $event): string => $event->starts_at->setTimezone($this->calendarTimezone)->toDateString());
    }

    #[Computed]
    public function summaries(): array
    {
        $summaries = [];
        foreach ($this->monthEvents->concat($this->gameNights->items())->unique('id') as $night) {
            $summaries[$night->id] = $this->browse->summary($night, Auth::user());
        }

        return $summaries;
    }

    public function refreshCalendar(): void
    {
        unset($this->monthStart, $this->calendarDays, $this->groups, $this->gameNights, $this->monthEvents, $this->eventsByDay, $this->calendarMetadata, $this->summaries);
    }

    /** @return array<string, array{subtext: string, variant: string}> */
    #[Computed]
    public function calendarMetadata(): array
    {
        $events = $this->monthEvents;
        $metadata = [];
        foreach ($events->groupBy(fn (GameNight $event): string => $event->starts_at->setTimezone($this->calendarTimezone)->toDateString()) as $date => $dayEvents) {
            $metadata[$date] = [
                'subtext' => (string) $dayEvents->count(),
                'variant' => $dayEvents->contains(fn (GameNight $event): bool => $event->canceled_at === null) ? 'success' : 'danger',
            ];
        }

        return $metadata;
    }
}; ?>

<section class="flex w-full min-w-0 flex-col gap-6" wire:poll.60s="refreshCalendar"
    x-data="{ view: window.matchMedia('(min-width: 1024px)').matches ? 'month' : 'agenda' }">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="max-w-xl">
            <p class="text-xs font-semibold tracking-widest text-accent-content">{{ __('SAVE A SEAT. MAKE A NIGHT OF IT.') }}</p>
            <flux:heading size="xl" level="1" class="mt-2">{{ __('Game nights') }}</flux:heading>
            <flux:text class="mt-2">{{ __('Find your next night around the table. See who’s hosting, check the seats, and make your plans.') }}</flux:text>
        </div>
        <flux:dropdown>
            <flux:button variant="primary" icon="plus" icon-trailing="chevron-down" class="min-h-11">{{ __('Plan a game night') }}</flux:button>
            <flux:menu>
                @forelse ($this->groups as $group)
                    <flux:menu.item :href="route('game-nights.create', $group)" wire:navigate wire:key="plan-group-{{ $group->id }}">{{ $group->name }}</flux:menu.item>
                @empty
                    <flux:menu.item :href="route('groups.index')" wire:navigate>{{ __('Create or join a group first') }}</flux:menu.item>
                @endforelse
            </flux:menu>
        </flux:dropdown>
    </div>

    <flux:card class="space-y-4 rounded-2xl!">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="w-full sm:max-w-xs">
                <flux:select wire:model.live="groupFilter" :label="__('Group')">
                    <flux:select.option value="">{{ __('All my groups') }}</flux:select.option>
                    @foreach ($this->groups as $group)
                        <flux:select.option :value="(string) $group->id" wire:key="filter-group-{{ $group->id }}">{{ $group->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:button.group aria-label="{{ __('Calendar display') }}">
                <flux:button icon="calendar-days" class="min-h-11 flex-1" x-on:click="view = 'month'" x-bind:aria-pressed="view === 'month'" x-bind:class="view === 'month' ? 'bg-teal-50! text-teal-900! dark:bg-teal-950! dark:text-teal-200!' : ''">{{ __('Month') }}</flux:button>
                <flux:button icon="list-bullet" class="min-h-11 flex-1" x-on:click="view = 'agenda'" x-bind:aria-pressed="view === 'agenda'" x-bind:class="view === 'agenda' ? 'bg-teal-50! text-teal-900! dark:bg-teal-950! dark:text-teal-200!' : ''">{{ __('Agenda') }}</flux:button>
            </flux:button.group>
        </div>
        <details class="group">
            <summary class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium text-zinc-600 dark:text-zinc-300">
                <flux:icon.adjustments-horizontal class="size-4" />{{ __('Date & timezone options') }}
                <span class="ml-auto text-xs font-normal">{{ str_replace('_', ' ', $calendarTimezone) }}</span>
            </summary>
            <div class="grid gap-4 pt-3 sm:grid-cols-2">
                <flux:input wire:model.live="displayMonth" type="month" min="1900-01" max="2199-12" :label="__('Jump to month')" />
                <flux:select wire:model.live="calendarTimezone" :label="__('Calendar timezone')" variant="listbox" searchable>
                    @foreach (DateTimeZone::listIdentifiers() as $timezone)
                        <flux:select.option :value="$timezone" wire:key="calendar-tz-{{ $timezone }}">{{ str_replace('_', ' ', $timezone) }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </details>
        <flux:error name="displayMonth" /><flux:error name="selectedDate" />
        @if ($groupFilter !== '' || $selectedDate !== null)
            <div class="flex flex-wrap gap-2 border-t border-zinc-100 pt-4 dark:border-zinc-700" aria-label="{{ __('Active filters') }}">
                @if ($groupFilter !== '')
                    <flux:button size="sm" variant="filled" icon-trailing="x-mark" wire:click="$set('groupFilter', '')" class="min-h-11 max-w-full whitespace-normal!" :aria-label="__('Clear group filter')">{{ $this->groups->firstWhere('id', (int) $groupFilter)?->name ?? __('Selected group') }}</flux:button>
                @endif
                @if ($selectedDate !== null)
                    <flux:button size="sm" variant="filled" icon-trailing="x-mark" wire:click="showMonth" class="min-h-11" :aria-label="__('Clear day filter')">{{ CarbonImmutable::parse($selectedDate)->format('M j, Y') }}</flux:button>
                @endif
            </div>
        @endif
    </flux:card>

    <div class="flex flex-wrap items-center justify-between gap-3" x-show="view === 'month' || !$wire.upcoming" x-cloak>
            <flux:heading size="lg" level="2" aria-live="polite">{{ $this->monthStart->format('F Y') }}</flux:heading>
            <div class="flex items-center gap-1">
                <flux:button variant="ghost" icon="chevron-left" wire:click="previousMonth" :disabled="$displayMonth === '1900-01'" :aria-label="__('Previous month')" class="min-h-11 min-w-11" />
                <flux:button variant="ghost" wire:click="currentMonth" class="min-h-11">{{ __('This month') }}</flux:button>
                <flux:button variant="ghost" icon="chevron-right" wire:click="nextMonth" :disabled="$displayMonth === '2199-12'" :aria-label="__('Next month')" class="min-h-11 min-w-11" />
            </div>
    </div>
    <div x-show="view === 'month'" x-cloak class="space-y-4" data-month-view>
        <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900" role="region" aria-label="{{ __('Month calendar') }}">
            <table class="w-full table-fixed border-collapse" aria-label="{{ __('Game nights in :month', ['month' => $this->monthStart->format('F Y')]) }}">
                <thead class="bg-canvas dark:bg-zinc-800"><tr>
                    @foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $weekday)
                        <th scope="col" class="py-3 text-center text-xs font-medium text-zinc-500 dark:text-zinc-400" wire:key="weekday-{{ $weekday }}"><abbr class="no-underline" title="{{ __($weekday) }}">{{ __(substr($weekday, 0, 3)) }}</abbr></th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @foreach (array_chunk($this->calendarDays, 7) as $week)
                        <tr wire:key="week-{{ $week[0]->toDateString() }}">
                            @foreach ($week as $day)
                                @php
                                    $date = $day->toDateString();
                                    $dayEvents = $this->eventsByDay->get($date, collect());
                                    $isToday = $date === now()->timezone($calendarTimezone)->toDateString();
                                @endphp
                                <td wire:key="day-{{ $date }}" data-calendar-date="{{ $date }}" @class(['h-20 border border-zinc-100 align-top lg:h-40 lg:p-1.5 dark:border-zinc-800', 'bg-zinc-50 text-zinc-400 dark:bg-zinc-950' => $day->format('Y-m') !== $displayMonth, 'bg-teal-50! dark:bg-teal-950!' => $selectedDate === $date])>
                                    <flux:button variant="ghost" wire:click="$set('selectedDate', '{{ $date }}')" x-on:click="$refs.agenda.scrollIntoView({ block: 'start' })" :aria-label="__('Show nights on :date', ['date' => $day->format('l, F j, Y')]).($dayEvents->isNotEmpty() ? ' · '.trans_choice(':count night|:count nights', $dayEvents->count()) : '')" :aria-pressed="$selectedDate === $date ? 'true' : 'false'" :aria-current="$isToday ? 'date' : null" :class="'min-h-11 w-full px-0! lg:w-11 '.($isToday ? 'bg-teal-800! text-white! dark:bg-teal-300! dark:text-teal-950!' : '')">{{ $day->format('j') }}</flux:button>
                                    @if ($dayEvents->isNotEmpty())
                                        <p class="pb-2 text-center text-xs font-medium text-accent-content lg:hidden" aria-hidden="true">{{ $dayEvents->count() }}<span class="sr-only"> {{ __('nights') }}</span><span class="mx-auto mt-1 block size-1 rounded-full bg-coral"></span></p>
                                    @endif
                                    <div class="hidden space-y-1.5 lg:block">
                                        @foreach ($dayEvents as $night)
                                            @php
                                                $summary = $this->summaries[$night->id];
                                            @endphp
                                            <a href="{{ route('game-nights.show', $night) }}" wire:navigate wire:key="calendar-night-{{ $night->id }}" @class(['block rounded-lg border-l-2 p-2 text-xs transition hover:bg-teal-100 dark:hover:bg-teal-900', 'border-teal-600 bg-teal-50 dark:bg-teal-950' => !$night->canceled_at, 'border-coral bg-zinc-100 dark:bg-zinc-800' => $night->canceled_at])>
                                                <p class="font-medium text-zinc-600 dark:text-zinc-300">{{ $night->starts_at->setTimezone($calendarTimezone)->format('g:i A T') }}</p>
                                                <p class="mt-1 break-words font-semibold text-zinc-900 dark:text-white">{{ $night->title }}</p>
                                                <p class="mt-1 truncate text-zinc-600 dark:text-zinc-400">{{ $night->group->name }}</p>
                                                <p class="mt-2 font-medium text-accent-content">{{ $summary['availability'] }}</p>
                                                <p class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('You: :status', ['status' => $summary['rsvp']]) }}</p>
                                            </a>
                                        @endforeach
                                    </div>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <flux:text size="sm">{{ __('Choose a date to see its nights below. Dates and times use :timezone.', ['timezone' => str_replace('_', ' ', $calendarTimezone)]) }}</flux:text>
    </div>

    <section class="space-y-4" aria-labelledby="agenda-heading" data-agenda-view x-ref="agenda">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <flux:heading size="lg" level="2" id="agenda-heading" aria-live="polite">{{ $selectedDate ? CarbonImmutable::parse($selectedDate)->format('l, F j, Y') : ($upcoming ? __('Upcoming nights') : $this->monthStart->format('F Y')) }}</flux:heading>
                <flux:text size="sm" class="mt-1">{{ trans_choice(':count night|:count nights', $this->gameNights->total()) }} · {{ str_replace('_', ' ', $calendarTimezone) }}</flux:text>
            </div>
            <flux:button variant="ghost" icon="arrow-path" wire:click="refreshCalendar" :aria-label="__('Refresh availability')" class="min-h-11 min-w-11" />
        </div>
        <div class="flex flex-wrap gap-2" aria-label="{{ __('Agenda date range') }}">
            <flux:button wire:click="clearDate" :variant="$upcoming && !$selectedDate ? 'primary' : 'outline'" :aria-pressed="$upcoming && !$selectedDate ? 'true' : 'false'" class="min-h-11">{{ __('Upcoming nights') }}</flux:button>
            <flux:button wire:click="showMonth" :variant="!$upcoming && !$selectedDate ? 'primary' : 'outline'" :aria-pressed="!$upcoming && !$selectedDate ? 'true' : 'false'" class="min-h-11">{{ __('List this month’s nights') }}</flux:button>
        </div>
        <div wire:loading.delay wire:target="groupFilter,calendarTimezone,displayMonth,previousMonth,nextMonth,currentMonth,showMonth,clearDate,selectedDate" role="status" class="text-sm text-accent-content">{{ __('Updating your nights…') }}</div>
        <div class="space-y-3">
            @forelse ($this->gameNights as $gameNight)
                @php
                    $summary = $this->summaries[$gameNight->id];
                    $attendees = collect([$gameNight->host])->merge($gameNight->invitations->where('status', RsvpStatus::Going)->pluck('user'))->filter()->unique('id');
                    $plannedGames = collect(preg_split('/\R/u', $gameNight->gameNames()))->map(fn ($name) => trim($name))->filter()->unique()->values();
                    $localStart = $gameNight->starts_at->setTimezone($calendarTimezone);
                    $canJoinOpen = $gameNight->open_to_group && $summary['rsvp'] === __('Can RSVP');
                    $needsReply = in_array($summary['rsvp'], [__('Invited'), __('Seat offered')]) && !$gameNight->canceled_at && $gameNight->starts_at->isFuture();
                @endphp
                <article wire:key="night-{{ $gameNight->id }}" @class(['rounded-2xl border bg-white p-4 sm:p-5 dark:bg-zinc-900', 'border-coral/60' => $needsReply, 'border-zinc-200 dark:border-zinc-700' => !$needsReply])>
                    <div class="grid min-w-0 gap-5 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
                    <div class="flex min-w-0 items-start gap-3 sm:gap-5">
                        <div class="flex w-14 shrink-0 flex-col items-center rounded-xl bg-amber-100 py-2 text-amber-950 dark:bg-amber-950 dark:text-amber-200" aria-hidden="true">
                            <span class="text-xs font-semibold uppercase">{{ $localStart->format('M') }}</span>
                            <span class="text-2xl font-semibold leading-tight">{{ $localStart->format('j') }}</span>
                            <span class="text-xs">{{ $localStart->format('D') }}</span>
                        </div>
                        <div class="min-w-0 flex-1 space-y-2">
                            <p class="break-words text-xs font-medium text-accent-content">{{ $gameNight->group->name }}</p>
                            <flux:heading size="lg" level="3" class="break-words"><flux:link :href="route('game-nights.show', $gameNight)" wire:navigate class="text-zinc-900! no-underline! hover:underline! dark:text-white!">{{ $gameNight->title }}</flux:link></flux:heading>
                            <p class="text-sm font-medium">{{ $localStart->format('D, M j, Y · g:i A T') }}</p>
                            <p class="break-words text-sm text-zinc-600 dark:text-zinc-400">{{ $gameNight->location }}</p>
                            <p class="break-words text-xs text-zinc-500 dark:text-zinc-400">{{ __('Hosted by :name', ['name' => $gameNight->host->name]) }}</p>
                        </div>
                    </div>
                    <section class="min-w-0 space-y-3" aria-label="{{ __('Who’s coming') }}">
                        <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('Who’s coming') }} · {{ $attendees->count() }}</p>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($attendees as $attendee)
                                <x-player-avatar :user="$attendee" size="sm" :title="$attendee->name" :aria-label="$attendee->name" wire:key="night-{{ $gameNight->id }}-attendee-{{ $attendee->id }}" />
                            @endforeach
                        </div>
                    </section>
                    <section class="min-w-0 space-y-3" aria-label="{{ __('Games being played') }}">
                        <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('Games being played') }}</p>
                        <ul class="grid grid-cols-3 gap-2 text-xs font-medium">
                            @forelse ($plannedGames->take(3) as $gameName)
                                <li class="min-w-0 space-y-1.5" wire:key="night-{{ $gameNight->id }}-game-{{ $loop->index }}">
                                    <x-game-box-art :name="$gameName" :src="$gameNight->selectedGames->firstWhere('name', $gameName)?->thumbnail_url" :title="$gameName" />
                                    <p class="break-words text-center">{{ $gameName }}</p>
                                </li>
                            @empty
                                <li class="col-span-3 font-normal text-zinc-500 dark:text-zinc-400">{{ __('Games to be decided') }}</li>
                            @endforelse
                        </ul>
                        @if ($plannedGames->count() > 3)
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('+:count more', ['count' => $plannedGames->count() - 3]) }}</p>
                        @endif
                    </section>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                        <div class="flex flex-wrap gap-2">
                            <flux:badge size="sm" :color="$gameNight->canceled_at ? 'red' : ($summary['availableSeats'] > 0 && $gameNight->starts_at->isFuture() ? 'teal' : 'zinc')">{{ $summary['availability'] }}</flux:badge>
                            @if ($gameNight->open_to_group)<flux:badge size="sm" color="teal">{{ __('Open to group') }}</flux:badge>@endif
                            <flux:badge size="sm" :color="$needsReply ? 'orange' : (in_array($summary['rsvp'], [__('Hosting'), __('Going')]) ? 'teal' : 'zinc')">{{ __('You: :status', ['status' => $summary['rsvp']]) }}</flux:badge>
                        </div>
                        <flux:button :href="route('game-nights.show', $gameNight)" wire:navigate :variant="$needsReply || $canJoinOpen ? 'primary' : 'ghost'" icon-trailing="arrow-right" class="min-h-11">{{ $needsReply ? __('Review invitation') : ($canJoinOpen ? __('RSVP to this night') : __('View game night')) }}</flux:button>
                    </div>
                </article>
            @empty
                <flux:card class="flex flex-col items-center gap-3 rounded-2xl! py-10! text-center">
                    <div class="rounded-2xl bg-amber-100 p-3 text-amber-900 dark:bg-amber-950 dark:text-amber-200"><flux:icon.calendar-days class="size-7" /></div>
                    <flux:heading size="lg">{{ __('No game nights here yet') }}</flux:heading>
                    <flux:text class="max-w-md">{{ __('Choose another date or plan a game night for one of your groups.') }}</flux:text>
                    @if ($selectedDate !== null || !$upcoming)
                        <flux:button wire:click="clearDate" variant="primary" class="min-h-11">{{ __('Show upcoming nights') }}</flux:button>
                    @elseif ($groupFilter !== '')
                        <flux:button wire:click="$set('groupFilter', '')" variant="primary" class="min-h-11">{{ __('Browse all my groups') }}</flux:button>
                    @else
                        <flux:button :href="route('groups.index')" wire:navigate class="min-h-11">{{ __('Explore my groups') }}</flux:button>
                    @endif
                </flux:card>
            @endforelse
        </div>
        <flux:pagination :paginator="$this->gameNights" />
        <flux:text size="sm">{{ __('Seat counts include the host and held waitlist offers. Availability refreshes every minute. Open a night to RSVP.') }}</flux:text>
    </section>
</section>
