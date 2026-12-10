<?php

namespace Database\Factories;

use App\Models\GameNight;
use App\Models\GameNightReminder;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GameNightReminder> */
class GameNightReminderFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'game_night_id' => GameNight::factory(),
            'user_id' => User::factory(),
            'starts_at' => fn (array $attributes) => GameNight::query()->whereKey($attributes['game_night_id'])->firstOrFail()->starts_at,
        ];
    }
}
