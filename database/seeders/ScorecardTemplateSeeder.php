<?php

namespace Database\Seeders;

use App\Models\ScorecardTemplate;
use Illuminate\Database\Seeder;

class ScorecardTemplateSeeder extends Seeder
{
    public function run(): void
    {
        ScorecardTemplate::factory()->create();
    }
}
