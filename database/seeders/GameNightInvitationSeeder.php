<?php

namespace Database\Seeders;

use App\Models\GameNightInvitation;
use App\Models\GroupMembership;
use Illuminate\Database\Seeder;

class GameNightInvitationSeeder extends Seeder
{
    public function run(): void
    {
        $invitation = GameNightInvitation::factory()->create();
        GroupMembership::factory()->for($invitation->gameNight->group)->for($invitation->user)->accepted()->create();
    }
}
