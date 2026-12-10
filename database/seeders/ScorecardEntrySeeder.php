<?php

namespace Database\Seeders;

use App\Models\ScorecardEntry;
use Illuminate\Database\Seeder;

class ScorecardEntrySeeder extends Seeder
{
    public function run(): void
    {
        ScorecardEntry::factory()->create();
    }
}
