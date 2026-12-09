<?php

namespace Database\Factories;

use App\Models\GameNightSeries;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GameNightSeries> */
class GameNightSeriesFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'frequency' => 'monthly',
            'first_date' => '2027-01-16',
            'repeat_until' => '2027-12-31',
            'weekday' => 6,
            'week_of_month' => 3,
            'timezone' => 'America/Chicago',
        ];
    }
}
