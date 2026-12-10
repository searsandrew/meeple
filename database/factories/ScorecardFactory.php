<?php

namespace Database\Factories;

use App\Actions\ScorecardLayouts;
use App\Models\GameNight;
use App\Models\Scorecard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Scorecard>
 */
class ScorecardFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'game_night_id' => GameNight::factory()->state(['starts_at' => now()->subHours(4), 'ends_at' => now()->subHour()]),
            'game_name' => 'Example game',
            'played_at' => now()->subHours(2),
            'definition' => fn () => array_replace(app(ScorecardLayouts::class)->blank(), ['gameName' => 'Example game']),
            'revision' => 1,
        ];
    }
}
