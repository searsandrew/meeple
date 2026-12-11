<?php

use App\Actions\BrowseGameNights;
use App\Models\GameNight;
use App\Models\Group;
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

        return $query->orderBy('starts_at')->orderBy('id')->paginate(12);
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

<section class="mx-auto flex w-full max-w-7xl flex-col gap-6" wire:poll.60s="refreshCalendar">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Game nights') }}</flux:heading>
            <flux:text class="mt-2">{{ __('Browse your month, check seats, and see your RSVP status across your groups.') }}</flux:text>
        </div>
        <flux:dropdown>
            <flux:button variant="primary" icon-trailing="chevron-down">{{ __('Plan a game night') }}</flux:button>
            <flux:menu>
                @forelse ($this->groups as $group)
                    <flux:menu.item :href="route('game-nights.create', $group)" wire:navigate wire:key="plan-group-{{ $group->id }}">{{ $group->name }}</flux:menu.item>
                @empty
                    <flux:menu.item :href="route('groups.index')" wire:navigate>{{ __('Create or join a group first') }}</flux:menu.item>
                @endforelse
            </flux:menu>
        </flux:dropdown>
    </div>
    <flux:card class="space-y-5">
        <div class="grid gap-4 sm:grid-cols-3">
            <flux:select wire:model.live="groupFilter" :label="__('Group')">
                <flux:select.option value="">{{ __('All my groups') }}</flux:select.option>
                @foreach ($this->groups as $group)<flux:select.option :value="(string) $group->id" wire:key="filter-group-{{ $group->id }}">{{ $group->name }}</flux:select.option>@endforeach
            </flux:select>
            <flux:select wire:model.live="calendarTimezone" :label="__('Calendar timezone')" variant="listbox" searchable>
                @foreach (DateTimeZone::listIdentifiers() as $timezone)<flux:select.option :value="$timezone" wire:key="calendar-tz-{{ $timezone }}">{{ str_replace('_', ' ', $timezone) }}</flux:select.option>@endforeach
            </flux:select>
            <flux:input wire:model.live="displayMonth" type="month" min="1900-01" max="2199-12" :label="__('Jump to month')" />
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="lg" level="2" aria-live="polite">{{ $this->monthStart->format('F Y') }}</flux:heading>
            <div class="flex flex-wrap gap-2">
                <flux:button wire:click="previousMonth" :disabled="$displayMonth === '1900-01'">{{ __('Previous month') }}</flux:button>
                <flux:button wire:click="currentMonth">{{ __('This month') }}</flux:button>
                <flux:button wire:click="nextMonth" :disabled="$displayMonth === '2199-12'">{{ __('Next month') }}</flux:button>
            </div>
        </div>
        <flux:text size="sm">{{ __('Dates and times use :timezone. Each night appears on its start date. Seat counts include the host and held waitlist offers. Open a game night to RSVP.', ['timezone' => $calendarTimezone]) }}</flux:text>
        <div class="max-w-full overflow-x-auto" role="region" aria-label="{{ __('Month calendar') }}" tabindex="0">
            <table class="w-full min-w-[56rem] table-fixed border-collapse" aria-label="{{ __('Game nights in :month', ['month' => $this->monthStart->format('F Y')]) }}">
                <thead><tr>
                    @foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $weekday)<th scope="col" class="border border-zinc-200 p-2 text-left text-sm font-medium dark:border-zinc-700" wire:key="weekday-{{ $weekday }}">{{ __($weekday) }}</th>@endforeach
                </tr></thead>
                <tbody>
                    @foreach (array_chunk($this->calendarDays, 7) as $week)
                        <tr wire:key="week-{{ $week[0]->toDateString() }}">
                            @foreach ($week as $day)
                                @php($date = $day->toDateString())
                                <td wire:key="day-{{ $date }}" data-calendar-date="{{ $date }}" @class(['h-36 border border-zinc-200 p-2 align-top dark:border-zinc-700', 'bg-zinc-50 dark:bg-zinc-900' => $day->format('Y-m') !== $displayMonth, 'bg-blue-50 dark:bg-blue-950' => $selectedDate === $date])>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <flux:button size="sm" variant="ghost" wire:click="$set('selectedDate', '{{ $date }}')" :aria-label="__('Show nights on :date', ['date' => $day->format('l, F j, Y')])" :aria-pressed="$selectedDate === $date ? 'true' : 'false'">{{ $day->format('j') }}</flux:button>
                                        @if ($date === now()->timezone($calendarTimezone)->toDateString())<flux:badge size="sm">{{ __('Today') }}</flux:badge>@endif
                                        @if (isset($this->calendarMetadata[$date]))<span class="text-xs text-zinc-500">{{ trans_choice(':count night|:count nights', (int) $this->calendarMetadata[$date]['subtext']) }}</span>@endif
                                    </div>
                                    <div class="space-y-3">
                                        @foreach ($this->eventsByDay->get($date, []) as $night)
                                            @php($summary = $this->summaries[$night->id])
                                            <div wire:key="calendar-night-{{ $night->id }}" class="space-y-1 rounded border border-zinc-200 p-2 text-xs dark:border-zinc-700">
                                                <flux:link :href="route('game-nights.show', $night)" wire:navigate class="block break-words text-sm font-medium">{{ $night->title }}</flux:link>
                                                <p>{{ $night->starts_at->setTimezone($calendarTimezone)->format('g:i A') }}</p>
                                                <p class="break-words">{{ $night->group->name }}</p>
                                                <p>{{ $summary['availability'] }}</p>
                                                <p>{{ __('You: :status', ['status' => $summary['rsvp']]) }}</p>
                                            </div>
                                        @endforeach
                                    </div>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <flux:error name="displayMonth" /><flux:error name="selectedDate" />
        <flux:text size="sm">{{ __('On smaller screens, scroll the calendar horizontally or use the list below. Availability can change; it refreshes every minute.') }}</flux:text>
        <div class="flex flex-wrap gap-3"><flux:button wire:click="showMonth">{{ __('List this month’s nights') }}</flux:button><flux:button wire:click="clearDate">{{ __('Show upcoming nights') }}</flux:button><flux:button wire:click="refreshCalendar">{{ __('Refresh availability') }}</flux:button></div>
    </flux:card>
    <div class="space-y-4">
        <flux:heading size="lg" level="2">{{ $selectedDate ? CarbonImmutable::parse($selectedDate)->format('l, F j, Y') : ($upcoming ? __('Upcoming nights') : $this->monthStart->format('F Y')) }}</flux:heading>
        @forelse ($this->gameNights as $gameNight)
            @php($summary = $this->summaries[$gameNight->id])
            <flux:card wire:key="night-{{ $gameNight->id }}" class="space-y-3">
                <flux:heading size="lg" class="break-words">{{ $gameNight->title }}</flux:heading>
                <flux:text>{{ $gameNight->starts_at->setTimezone($calendarTimezone)->format('D, M j, Y · g:i A') }} · {{ $calendarTimezone }}</flux:text>
                <flux:text>{{ $gameNight->group->name }} · {{ __('Hosted by :name', ['name' => $gameNight->host->name]) }}</flux:text>
                <div class="flex flex-wrap gap-2"><flux:badge size="sm" :color="$gameNight->canceled_at ? 'red' : 'zinc'">{{ $summary['availability'] }}</flux:badge><flux:badge size="sm">{{ __('You: :status', ['status' => $summary['rsvp']]) }}</flux:badge></div>
                <flux:button :href="route('game-nights.show', $gameNight)" wire:navigate>{{ __('View game night') }}</flux:button>
            </flux:card>
        @empty
            <flux:card class="space-y-2"><flux:heading>{{ __('No game nights here yet') }}</flux:heading><flux:text>{{ __('Choose another date or plan a game night for one of your groups.') }}</flux:text></flux:card>
        @endforelse
        <flux:pagination :paginator="$this->gameNights" />
    </div>
</section>
