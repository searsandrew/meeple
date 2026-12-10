<?php

namespace Database\Seeders;

use App\Models\GameNight;
use App\Models\GameNightReminder;
use Illuminate\Database\Seeder;

class GameNightReminderSeeder extends Seeder
{
    public function run(): void
    {
        $gameNight = GameNight::factory()->create();
        GameNightReminder::factory()->for($gameNight)->for($gameNight->host, 'user')->create();
    }
}
