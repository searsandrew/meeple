<?php

use App\Models\GameNight;
use App\Models\Group;
use Carbon\CarbonImmutable;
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

    public function updated(string $property): void
    {
        $validator = Validator::make([
            'selectedDate' => $this->selectedDate,
            'calendarTimezone' => $this->calendarTimezone,
            'groupFilter' => $this->groupFilter,
        ], [
            'selectedDate' => ['nullable', 'date_format:Y-m-d'],
            'calendarTimezone' => ['required', 'timezone:all'],
            'groupFilter' => ['nullable', 'integer'],
        ]);
        if ($validator->fails()) {
            foreach (['selectedDate', 'calendarTimezone', 'groupFilter'] as $field) {
                if ($validator->errors()->has($field)) {
                    $this->reset($field);
                }
            }
            $this->resetPage();
            throw ValidationException::withMessages($validator->errors()->toArray());
        }
        $this->resetPage();
    }

    public function clearDate(): void
    {
        $this->selectedDate = null;
        $this->resetPage();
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
        return GameNight::query()->visibleTo(Auth::user())
            ->when($this->groupFilter !== '', fn (Builder $query) => $query->where('group_id', $this->groupFilter));
    }

    /** @return LengthAwarePaginator<int, GameNight> */
    #[Computed]
    public function gameNights(): LengthAwarePaginator
    {
        $query = $this->eventsQuery()->with(['host', 'group', 'invitations' => fn ($query) => $query->where('user_id', Auth::id())]);
        if ($this->selectedDate) {
            $start = CarbonImmutable::parse($this->selectedDate, $this->calendarTimezone)->startOfDay();
            $query->where('starts_at', '>=', $start->utc())->where('starts_at', '<', $start->addDay()->utc());
        } else {
            $query->where('starts_at', '>=', now());
        }

        return $query->orderBy('starts_at')->orderBy('id')->paginate(12);
    }

    /** @return array<string, array{subtext: string, variant: string}> */
    #[Computed]
    public function calendarMetadata(): array
    {
        $events = $this->eventsQuery()->get(['id', 'starts_at', 'canceled_at']);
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

<section class="mx-auto flex w-full max-w-6xl flex-col gap-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Game nights') }}</flux:heading>
        <flux:text class="mt-2">{{ __('See what is coming up across your gaming groups, or choose a date on the calendar.') }}</flux:text>
    </div>
    <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
        <flux:card class="space-y-5">
            <flux:select wire:model.live="groupFilter" :label="__('Group')">
                <flux:select.option value="">{{ __('All my groups') }}</flux:select.option>
                @foreach ($this->groups as $group)
                    <flux:select.option :value="(string) $group->id" wire:key="filter-group-{{ $group->id }}">{{ $group->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="calendarTimezone" :label="__('Calendar timezone')" variant="listbox" searchable>
                @foreach (DateTimeZone::listIdentifiers() as $timezone)
                    <flux:select.option :value="$timezone" wire:key="calendar-tz-{{ $timezone }}">{{ str_replace('_', ' ', $timezone) }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="overflow-x-auto" wire:key="calendar-{{ $groupFilter }}-{{ $calendarTimezone }}" x-data="{ dates: {{ Illuminate\Support\Js::from($this->calendarMetadata) }} }">
                <flux:calendar wire:model.live="selectedDate" selectable-header with-today size="xs" x-init="$nextTick(() => $el.resetMetadata(dates))" />
            </div>
            <flux:error name="selectedDate" />
            <flux:text size="sm">{{ __('Numbers show game nights on each date. Red means all dates that day are canceled. Calendar dates and list times use the timezone above.') }}</flux:text>
            <flux:button wire:click="clearDate" class="w-full">{{ __('Show upcoming nights') }}</flux:button>
        </flux:card>

        <div class="space-y-4 lg:col-span-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading size="lg" level="2">{{ $selectedDate ? CarbonImmutable::parse($selectedDate)->format('l, F j, Y') : __('Upcoming nights') }}</flux:heading>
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
            @forelse ($this->gameNights as $gameNight)
                <flux:card wire:key="night-{{ $gameNight->id }}" class="space-y-3">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <flux:heading size="lg">{{ $gameNight->title }}</flux:heading>
                        @if ($gameNight->canceled_at)<flux:badge color="red" size="sm">{{ __('Canceled') }}</flux:badge>@endif
                    </div>
                    <flux:text>{{ $gameNight->starts_at->setTimezone($calendarTimezone)->format('D, M j, Y · g:i A') }} · {{ $calendarTimezone }}</flux:text>
                    <flux:text>{{ $gameNight->group->name }} · {{ __('Hosted by :name', ['name' => $gameNight->host->name]) }}</flux:text>
                    @if ($gameNight->invitations->first() && $gameNight->invitations->first()->status !== App\Models\RsvpStatus::Revoked)
                        <flux:badge size="sm">{{ $gameNight->invitations->first()->status->label() }}</flux:badge>
                    @endif
                    <flux:button :href="route('game-nights.show', $gameNight)" wire:navigate>{{ __('View game night') }}</flux:button>
                </flux:card>
            @empty
                <flux:card class="space-y-2">
                    <flux:heading>{{ __('No game nights here yet') }}</flux:heading>
                    <flux:text>{{ __('Choose another date or plan a game night for one of your groups.') }}</flux:text>
                </flux:card>
            @endforelse
            <flux:pagination :paginator="$this->gameNights" />
        </div>
    </div>
</section>
