<?php

namespace Database\Seeders;

use App\Models\GamePlayParticipant;
use Illuminate\Database\Seeder;

class GamePlayParticipantSeeder extends Seeder
{
    public function run(): void
    {
        GamePlayParticipant::factory()->create();
    }
}
