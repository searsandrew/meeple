<?php

namespace Database\Seeders;

use App\Models\AdminAuditLog;
use Illuminate\Database\Seeder;

class AdminAuditLogSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        AdminAuditLog::factory()->count(3)->create();
    }
}
