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
        Schema::create('game_nights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('host_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('series_id')->nullable()->constrained('game_night_series')->nullOnDelete();
            $table->date('scheduled_date');
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('location', 255);
            $table->text('games')->nullable();
            $table->unsignedSmallInteger('capacity');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('timezone', 64);
            $table->boolean('is_exception')->default(false);
            $table->timestamp('canceled_at')->nullable();
            $table->unique(['series_id', 'scheduled_date']);
            $table->index(['group_id', 'starts_at']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_nights');
    }
};
