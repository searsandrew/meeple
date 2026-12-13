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
        Schema::table('users', function (Blueprint $table): void {
            $table->string('player_code', 8)->nullable()->unique();
        });

        DB::table('users')->whereNull('player_code')->orderBy('id')->chunkById(500, function (Collection $users): void {
            foreach ($users as $user) {
                do {
                    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                    $code = '';
                    for ($index = 0; $index < 8; $index++) {
                        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                    }
                } while (DB::table('users')->where('player_code', $code)->exists());
                DB::table('users')->where('id', $user->id)->update(['player_code' => $code]);
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('player_code', 8)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['player_code']);
            $table->dropColumn('player_code');
        });
    }
};
