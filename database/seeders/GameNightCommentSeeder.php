<?php

namespace Database\Seeders;

use App\Models\GameNightComment;
use Illuminate\Database\Seeder;

class GameNightCommentSeeder extends Seeder
{
    public function run(): void
    {
        GameNightComment::factory()->create();
    }
}
