<?php

namespace Database\Factories;

use App\Models\Friendship;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Friendship> */
class FriendshipFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'friend_id' => User::factory(), 'requested_by' => fn (array $attributes) => $attributes['user_id'], 'accepted_at' => null];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Friendship $friendship): void {
            if ($friendship->user_id > $friendship->friend_id) {
                [$friendship->user_id, $friendship->friend_id] = [$friendship->friend_id, $friendship->user_id];
            }
        });
    }

    public function accepted(): static
    {
        return $this->state(fn (): array => ['accepted_at' => now()]);
    }
}
