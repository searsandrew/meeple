<?php

namespace Database\Seeders;

use App\Models\GameNight;
use Illuminate\Database\Seeder;

class GameNightSeeder extends Seeder
{
    public function run(): void
    {
        GameNight::factory()->create();
    }
}
