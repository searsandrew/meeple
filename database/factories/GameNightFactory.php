<?php

namespace Database\Factories;

use App\Models\GameNight;
use App\Models\Group;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GameNight> */
class GameNightFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'host_id' => fn (array $attributes): int => Group::query()->whereKey($attributes['group_id'])->firstOrFail()->owner_id,
            'title' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'location' => 'The game room',
            'games' => 'Cascadia',
            'capacity' => 6,
            'scheduled_date' => now()->addMonth()->toDateString(),
            'starts_at' => now()->addMonth()->startOfDay()->setHour(18),
            'ends_at' => now()->addMonth()->startOfDay()->setHour(22),
            'timezone' => 'America/Chicago',
            'is_exception' => false,
        ];
    }

    public function canceled(): static
    {
        return $this->state(fn (array $attributes): array => ['canceled_at' => now()]);
    }
}
