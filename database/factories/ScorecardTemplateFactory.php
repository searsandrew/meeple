<?php

namespace Database\Factories;

use App\Actions\ScorecardLayouts;
use App\Models\Group;
use App\Models\ScorecardTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScorecardTemplate>
 */
class ScorecardTemplateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'user_id' => fn (array $attributes) => Group::query()->whereKey($attributes['group_id'])->firstOrFail()->owner_id,
            'game_name' => 'Example game',
            'revision' => 1,
            'name' => 'My scorecard',
            'definition' => fn () => array_replace(app(ScorecardLayouts::class)->blank(), ['gameName' => 'Example game']),
        ];
    }
}
