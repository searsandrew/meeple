<?php

namespace Database\Factories;

use App\Models\GameNight;
use App\Models\GameNightFoodItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GameNightFoodItem> */
class GameNightFoodItemFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'game_night_id' => GameNight::factory(),
            'user_id' => fn (array $attributes): int => GameNight::query()->whereKey($attributes['game_night_id'])->firstOrFail()->host_id,
            'name' => 'Snacks',
            'notes' => 'Enough to share.',
        ];
    }
}
