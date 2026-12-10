<?php

namespace Database\Factories;

use App\Models\GameNight;
use App\Models\GamePlay;
use App\Models\PlayOutcome;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GamePlay>
 */
class GamePlayFactory extends Factory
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
            'game_name' => 'Cascadia',
            'played_at' => now()->subHours(2),
            'outcome' => PlayOutcome::Competitive,
            'revision' => 1,
        ];
    }
}
