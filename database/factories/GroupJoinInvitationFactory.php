<?php

namespace Database\Factories;

use App\Models\Group;
use App\Models\GroupJoinInvitation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<GroupJoinInvitation> */
class GroupJoinInvitationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'invited_by' => fn (array $attributes): int => Group::query()->whereKey($attributes['group_id'])->firstOrFail()->owner_id,
            'email' => fake()->unique()->safeEmail(),
            'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(7),
        ];
    }
}
