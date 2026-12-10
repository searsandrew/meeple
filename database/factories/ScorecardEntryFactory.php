<?php

namespace Database\Factories;

use App\Models\Scorecard;
use App\Models\ScorecardEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScorecardEntry>
 */
class ScorecardEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scorecard_id' => Scorecard::factory(),
            'user_id' => fn (array $attributes): int => Scorecard::query()->whereKey($attributes['scorecard_id'])->firstOrFail()->gameNight->host_id,
            'revision' => 1,
        ];
    }
}
