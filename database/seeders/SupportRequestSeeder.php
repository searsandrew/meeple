<?php

namespace Database\Seeders;

use App\Models\SupportRequest;
use Illuminate\Database\Seeder;

class SupportRequestSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        SupportRequest::factory()->count(3)->create();
    }
}
