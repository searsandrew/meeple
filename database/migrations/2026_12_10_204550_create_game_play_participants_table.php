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
        Schema::create('game_play_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_play_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('score', 12, 2)->nullable();
            $table->boolean('is_winner')->default(false);
            $table->unique(['game_play_id', 'user_id']);
            $table->index(['user_id', 'game_play_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_play_participants');
    }
};
