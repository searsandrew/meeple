<?php

namespace Database\Factories;

use App\Models\ScorecardRating;
use App\Models\ScorecardTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScorecardRating>
 */
class ScorecardRatingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scorecard_template_id' => ScorecardTemplate::factory(),
            'user_id' => User::factory(),
            'rating' => 4,
        ];
    }
}
