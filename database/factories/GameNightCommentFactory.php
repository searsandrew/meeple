<?php

namespace Database\Factories;

use App\Models\GameNight;
use App\Models\GameNightComment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GameNightComment> */
class GameNightCommentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'game_night_id' => GameNight::factory(),
            'user_id' => fn (array $attributes): int => GameNight::query()->whereKey($attributes['game_night_id'])->firstOrFail()->host_id,
            'body' => fake()->sentence(),
        ];
    }
}
