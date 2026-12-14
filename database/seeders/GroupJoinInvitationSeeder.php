<?php

namespace Database\Seeders;

use App\Models\GroupJoinInvitation;
use Illuminate\Database\Seeder;

class GroupJoinInvitationSeeder extends Seeder
{
    public function run(): void
    {
        GroupJoinInvitation::factory()->create();
    }
}
