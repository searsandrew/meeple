<?php

namespace Database\Factories;

use App\Models\ScorecardComment;
use App\Models\ScorecardTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScorecardComment>
 */
class ScorecardCommentFactory extends Factory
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
            'body' => fake()->sentence(),
        ];
    }
}
