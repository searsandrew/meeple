<?php

namespace Database\Seeders;

use App\Models\GameNightFoodItem;
use Illuminate\Database\Seeder;

class GameNightFoodItemSeeder extends Seeder
{
    public function run(): void
    {
        GameNightFoodItem::factory()->create();
    }
}
