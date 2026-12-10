<?php

namespace Database\Seeders;

use App\Models\ScorecardComment;
use Illuminate\Database\Seeder;

class ScorecardCommentSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        ScorecardComment::factory()->create();
    }
}
