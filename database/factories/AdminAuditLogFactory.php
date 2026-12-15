<?php

namespace Database\Factories;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AdminAuditLog> */
class AdminAuditLogFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['actor_id' => User::factory()->admin(), 'user_id' => User::factory(), 'action' => 'import_reset', 'reason' => fake()->sentence()];
    }
}
