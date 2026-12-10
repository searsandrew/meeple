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
        Schema::create('game_night_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_night_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('invited');
            $table->timestamp('waitlisted_at')->nullable();
            $table->timestamp('offer_expires_at')->nullable();
            $table->uuid('offer_token')->nullable();
            $table->unique(['game_night_id', 'user_id']);
            $table->index(['game_night_id', 'status', 'waitlisted_at']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_night_invitations');
    }
};
