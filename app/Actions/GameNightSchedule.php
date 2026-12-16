<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\GameNightSeries;
use App\Models\Group;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type GameNightData array{title: string, description: string, location: string, games: string, gameIds?: list<int>, openToGroup?: bool, capacity: int, date: string, startTime: string, endTime: string, endsNextDay: bool, timezone: string, frequency: string, repeatUntil: string}
 */
class GameNightSchedule
{
    public function __construct(
        private GameNightAttendance $attendance,
        private NotifyGameNightChanges $notifications,
        private ManageGameLibrary $library,
    ) {}

    /**
     * @param  GameNightData  $data
     * @return list<string>
     */
    public function dates(array $data): array
    {
        $first = CarbonImmutable::parse($data['date'], 'UTC')->startOfDay();
        if ($data['frequency'] === 'none') {
            return [$first->toDateString()];
        }

        $until = CarbonImmutable::parse($data['repeatUntil'], 'UTC')->startOfDay();
        if ($until->lt($first) || $until->gt($first->addYears(2))) {
            throw ValidationException::withMessages(['form.repeatUntil' => __('Choose an end date within two years of the first game night.')]);
        }

        $dates = [];
        if ($data['frequency'] === 'weekly') {
            for ($date = $first; $date->lte($until); $date = $date->addWeek()) {
                $dates[] = $date->toDateString();
            }

            return $dates;
        }

        $ordinal = intdiv($first->day - 1, 7);
        for ($month = $first->startOfMonth(); $month->lte($until); $month = $month->addMonth()) {
            $date = $month->addDays(($first->dayOfWeek - $month->dayOfWeek + 7) % 7 + $ordinal * 7);
            if ($date->month === $month->month && $date->gte($first) && $date->lte($until)) {
                $dates[] = $date->toDateString();
            }
        }

        return $dates;
    }

    /** @param GameNightData $data */
    public function create(Group $group, User $host, array $data): GameNight
    {
        return DB::transaction(function () use ($group, $host, $data): GameNight {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            Gate::forUser($host)->authorize('create', [GameNight::class, $group]);
            $dates = $this->dates($data);
            $this->library->addFromEvent($host, $data['games']);
            $series = null;
            if ($data['frequency'] !== 'none') {
                $first = CarbonImmutable::parse($data['date'], 'UTC');
                $series = GameNightSeries::query()->create([
                    'frequency' => $data['frequency'],
                    'first_date' => $data['date'],
                    'repeat_until' => $data['repeatUntil'],
                    'weekday' => $first->dayOfWeek,
                    'week_of_month' => $data['frequency'] === 'monthly' ? intdiv($first->day - 1, 7) + 1 : null,
                    'timezone' => $data['timezone'],
                ]);
            }

            $firstEvent = null;
            foreach ($dates as $date) {
                $gameNight = new GameNight($this->attributes($data, $date));
                $gameNight->group()->associate($group);
                $gameNight->host()->associate($host);
                $gameNight->series()->associate($series);
                $gameNight->scheduled_date = $date;
                $gameNight->save();
                $gameNight->selectedGames()->sync($data['gameIds'] ?? []);
                $firstEvent ??= $gameNight;
            }

            return $firstEvent;
        });
    }

    /** @param GameNightData $data */
    public function update(GameNight $gameNight, User $host, array $data, string $scope): void
    {
        DB::transaction(function () use ($gameNight, $host, $data, $scope): void {
            $gameNight = $this->lockGameNight($gameNight);
            Gate::forUser($host)->authorize('update', $gameNight);
            $this->validateScope($gameNight, $scope);
            $data['openToGroup'] ??= $gameNight->open_to_group;
            $this->library->addFromEvent($host, $data['games']);

            if ($scope === 'single') {
                $this->attendance->checkCapacity($gameNight, $data['capacity']);
                $changed = $this->saveEvent($gameNight, [
                    ...$this->attributes($data, $data['date']),
                    'is_exception' => $gameNight->series_id !== null,
                ], $data['gameIds'] ?? null);
                $this->attendance->reconcile($gameNight);
                if ($changed) {
                    $this->notifications->send([$gameNight], canceled: false);
                }

                return;
            }

            $events = $this->following($gameNight)->whereNull('canceled_at')->where('starts_at', '>', now())
                ->where(function (Builder $query) use ($gameNight): void {
                    $query->where('is_exception', false)->orWhereKey($gameNight->id);
                })->orderBy('id')->lockForUpdate()->get();

            $changedEvents = [];
            foreach ($events as $event) {
                $this->attendance->checkCapacity($event, $data['capacity']);
                $date = $event->starts_at->setTimezone($event->timezone)->toDateString();
                if ($this->saveEvent($event, $this->attributes($data, $date), $data['gameIds'] ?? null)) {
                    $changedEvents[] = $event;
                }
                $this->attendance->reconcile($event);
            }
            $this->notifications->send($changedEvents, canceled: false);
        });
    }

    public function cancel(GameNight $gameNight, User $host, string $scope): void
    {
        DB::transaction(function () use ($gameNight, $host, $scope): void {
            $gameNight = $this->lockGameNight($gameNight);
            Gate::forUser($host)->authorize('update', $gameNight);
            $this->validateScope($gameNight, $scope);

            if ($scope === 'single') {
                $this->saveEvent($gameNight, ['canceled_at' => now(), 'is_exception' => $gameNight->series_id !== null]);
                $this->attendance->reconcile($gameNight);
                $this->notifications->send([$gameNight], canceled: true);

                return;
            }

            $events = $this->following($gameNight)->whereNull('canceled_at')->where('starts_at', '>', now())
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($events as $event) {
                $this->saveEvent($event, ['canceled_at' => now()]);
                $this->attendance->reconcile($event);
            }
            $this->notifications->send(array_values($events->all()), canceled: true);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>|null  $gameIds
     */
    private function saveEvent(GameNight $event, array $attributes, ?array $gameIds = null): bool
    {
        if ($gameIds !== null) {
            app(ManagePlannedGames::class)->assertRetained($event, $gameIds, (string) ($attributes['games'] ?? $event->games));
        }
        $event->fill($attributes);
        $changed = $event->isDirty(['title', 'description', 'location', 'games', 'capacity', 'starts_at', 'ends_at', 'timezone', 'canceled_at', 'open_to_group']);
        if ($gameIds !== null) {
            $changes = $event->selectedGames()->sync($gameIds);
            $changed = $changed || $changes['attached'] !== [] || $changes['detached'] !== [];
            $event->unsetRelation('selectedGames');
        }
        if ($changed) {
            $event->calendar_sequence++;
        }
        $event->save();

        return $changed;
    }

    private function lockGameNight(GameNight $gameNight): GameNight
    {
        if ($gameNight->series_id !== null) {
            GameNightSeries::query()->whereKey($gameNight->series_id)->lockForUpdate()->firstOrFail();
        }

        return GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
    }

    private function validateScope(GameNight $gameNight, string $scope): void
    {
        if (! in_array($scope, ['single', 'future'], true) || ($scope === 'future' && $gameNight->series_id === null)) {
            throw ValidationException::withMessages(['scope' => __('Choose a valid scope for this game night.')]);
        }
    }

    /** @return Builder<GameNight> */
    private function following(GameNight $gameNight): Builder
    {
        return GameNight::query()->where('series_id', $gameNight->series_id)
            ->where('scheduled_date', '>=', $gameNight->scheduled_date);
    }

    /**
     * @param  GameNightData  $data
     * @return array{title: string, description: string, location: string, games: string, capacity: int, open_to_group: bool, timezone: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable}
     */
    private function attributes(array $data, string $date): array
    {
        $start = $this->localTime($date, $data['startTime'], $data['timezone'], 'startTime');
        $endDate = $data['endsNextDay'] ? CarbonImmutable::parse($date, 'UTC')->addDay()->toDateString() : $date;
        $end = $this->localTime($endDate, $data['endTime'], $data['timezone'], 'endTime');
        if ($start->lte(now())) {
            throw ValidationException::withMessages(['form.date' => __('Game nights must start in the future.')]);
        }
        if ($end->lte($start)) {
            throw ValidationException::withMessages(['form.endTime' => __('End time must be after the start time. Select next day for an overnight game night.')]);
        }

        return [
            'title' => $data['title'],
            'description' => $data['description'],
            'location' => $data['location'],
            'games' => $data['games'],
            'capacity' => $data['capacity'],
            'open_to_group' => $data['openToGroup'] ?? false,
            'timezone' => $data['timezone'],
            'starts_at' => $start->utc(),
            'ends_at' => $end->utc(),
        ];
    }

    private function localTime(string $date, string $time, string $timezone, string $field): CarbonImmutable
    {
        $local = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, $timezone);
        if ($local === null || $local->format('Y-m-d H:i') !== $date.' '.$time) {
            throw ValidationException::withMessages(['form.'.$field => __('The time :time does not exist on :date in :timezone due to a clock change. Choose another time.', compact('time', 'date', 'timezone'))]);
        }

        return $local;
    }
}
