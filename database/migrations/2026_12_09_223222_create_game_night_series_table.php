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
        Schema::create('game_night_series', function (Blueprint $table) {
            $table->id();
            $table->string('frequency', 20);
            $table->date('first_date');
            $table->date('repeat_until');
            $table->unsignedTinyInteger('weekday');
            $table->unsignedTinyInteger('week_of_month')->nullable();
            $table->string('timezone', 64);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_night_series');
    }
};
