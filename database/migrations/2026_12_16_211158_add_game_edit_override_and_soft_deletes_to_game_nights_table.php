<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('game_nights', function (Blueprint $table): void {
            $table->boolean('games_editing_unlocked')->default(false);
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('game_nights', function (Blueprint $table): void {
            $table->dropColumn(['games_editing_unlocked', 'deleted_at']);
        });
    }
};
