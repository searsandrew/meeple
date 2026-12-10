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
        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bgg_id')->unique();
            $table->string('name');
            $table->unsignedInteger('year_published')->nullable();
            $table->string('thumbnail_url', 2000)->nullable();
            $table->unsignedInteger('min_players')->nullable();
            $table->unsignedInteger('max_players')->nullable();
            $table->unsignedInteger('playing_time')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('games');
    }
};
