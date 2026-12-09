<?php

namespace App\Livewire\Forms;

use App\Actions\GameNightSchedule;
use App\Models\GameNight;
use Illuminate\Validation\Rule;
use Livewire\Form;

/** @phpstan-import-type GameNightData from GameNightSchedule */
class GameNightForm extends Form
{
    public string $title = '';

    public string $description = '';

    public string $location = '';

    public string $games = '';

    public int|string $capacity = 6;

    public string $date = '';

    public string $startTime = '18:00';

    public string $endTime = '22:00';

    public bool $endsNextDay = false;

    public string $timezone = 'America/Chicago';

    public string $frequency = 'none';

    public string $repeatUntil = '';

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['required', 'string', 'max:255'],
            'games' => ['nullable', 'string', 'max:2000'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
            'date' => ['required', 'date_format:Y-m-d'],
            'startTime' => ['required', 'date_format:H:i'],
            'endTime' => ['required', 'date_format:H:i'],
            'endsNextDay' => ['boolean'],
            'timezone' => ['required', 'timezone:all'],
            'frequency' => ['required', Rule::in(['none', 'weekly', 'monthly'])],
            'repeatUntil' => [Rule::excludeIf($this->frequency === 'none'), 'required', 'date_format:Y-m-d', 'after_or_equal:date'],
        ];
    }

    public function setGameNight(GameNight $gameNight): void
    {
        $this->title = $gameNight->title;
        $this->description = $gameNight->description ?? '';
        $this->location = $gameNight->location;
        $this->games = $gameNight->games ?? '';
        $this->capacity = $gameNight->capacity;
        $this->timezone = $gameNight->timezone;
        $start = $gameNight->starts_at->setTimezone($gameNight->timezone);
        $end = $gameNight->ends_at->setTimezone($gameNight->timezone);
        $this->date = $start->toDateString();
        $this->startTime = $start->format('H:i');
        $this->endTime = $end->format('H:i');
        $this->endsNextDay = $end->toDateString() !== $start->toDateString();
    }

    /** @return GameNightData */
    public function data(): array
    {
        $this->title = trim($this->title);
        $this->location = trim($this->location);

        $this->validate();

        return [
            'title' => $this->title,
            'description' => $this->description,
            'location' => $this->location,
            'games' => $this->games,
            'capacity' => (int) $this->capacity,
            'date' => $this->date,
            'startTime' => $this->startTime,
            'endTime' => $this->endTime,
            'endsNextDay' => $this->endsNextDay,
            'timezone' => $this->timezone,
            'frequency' => $this->frequency,
            'repeatUntil' => $this->repeatUntil,
        ];
    }
}
