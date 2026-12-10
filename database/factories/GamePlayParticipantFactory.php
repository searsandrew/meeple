<?php

namespace Database\Factories;

use App\Models\GamePlay;
use App\Models\GamePlayParticipant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GamePlayParticipant>
 */
class GamePlayParticipantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'game_play_id' => GamePlay::factory(),
            'user_id' => fn (array $attributes): int => GamePlay::query()->whereKey($attributes['game_play_id'])->firstOrFail()->gameNight->host_id,
            'score' => 100,
            'is_winner' => true,
        ];
    }
}
