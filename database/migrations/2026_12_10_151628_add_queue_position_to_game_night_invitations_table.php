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
        Schema::table('game_night_invitations', function (Blueprint $table) {
            $table->unsignedBigInteger('queue_position')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('game_night_invitations', function (Blueprint $table) {
            $table->dropColumn('queue_position');
        });
    }
};
