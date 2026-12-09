<?php

namespace Database\Seeders;

use App\Models\GameNightSeries;
use Illuminate\Database\Seeder;

class GameNightSeriesSeeder extends Seeder
{
    public function run(): void
    {
        GameNightSeries::factory()->create();
    }
}
