<?php

namespace Database\Seeders;

use App\Models\GroupMembership;
use Illuminate\Database\Seeder;

class GroupMembershipSeeder extends Seeder
{
    public function run(): void
    {
        GroupMembership::factory()->accepted()->create();
    }
}
