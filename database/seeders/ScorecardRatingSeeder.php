<?php

namespace Database\Seeders;

use App\Models\ScorecardRating;
use Illuminate\Database\Seeder;

class ScorecardRatingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        ScorecardRating::factory()->create();
    }
}
