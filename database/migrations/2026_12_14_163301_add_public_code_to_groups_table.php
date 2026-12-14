<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table): void {
            $table->string('public_code', 8)->nullable()->unique();
        });

        DB::table('groups')->whereNull('public_code')->orderBy('id')->chunkById(500, function (Collection $groups): void {
            foreach ($groups as $group) {
                do {
                    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                    $code = '';
                    for ($index = 0; $index < 8; $index++) {
                        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                    }
                } while (DB::table('groups')->where('public_code', $code)->exists());
                DB::table('groups')->where('id', $group->id)->update(['public_code' => $code]);
            }
        });

    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table): void {
            $table->dropUnique(['public_code']);
            $table->dropColumn('public_code');
        });
    }
};
