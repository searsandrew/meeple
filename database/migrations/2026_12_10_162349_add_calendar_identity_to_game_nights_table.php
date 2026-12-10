<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('game_nights', function (Blueprint $table) {
            $table->uuid('calendar_uid')->nullable()->unique();
            $table->unsignedInteger('calendar_sequence')->default(0);
        });

        /** @param Collection<int, stdClass> $events */
        $assignIdentifiers = function (Collection $events): void {
            foreach ($events as $event) {
                DB::table('game_nights')->where('id', $event->id)->update(['calendar_uid' => Str::uuid()->toString()]);
            }
        };
        DB::table('game_nights')->select('id')->chunkById(100, $assignIdentifiers);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('game_nights', function (Blueprint $table) {
            $table->dropUnique(['calendar_uid']);
            $table->dropColumn(['calendar_uid', 'calendar_sequence']);
        });
    }
};
