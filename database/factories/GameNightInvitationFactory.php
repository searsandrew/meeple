<?php

namespace Database\Factories;

use App\Models\GameNight;
use App\Models\GameNightInvitation;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<GameNightInvitation> */
class GameNightInvitationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'game_night_id' => GameNight::factory(),
            'user_id' => User::factory(),
            'status' => RsvpStatus::Invited,
        ];
    }

    public function going(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => RsvpStatus::Going]);
    }

    public function waitlisted(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => RsvpStatus::Waitlisted, 'waitlisted_at' => now(), 'queue_position' => 1]);
    }

    public function offered(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => RsvpStatus::Offered, 'waitlisted_at' => now(),
            'offer_expires_at' => now()->addHours(24), 'offer_token' => Str::uuid()->toString(),
        ]);
    }
}
