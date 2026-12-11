<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_nights', function (Blueprint $table): void {
            $table->boolean('open_to_group')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('game_nights', function (Blueprint $table): void {
            $table->dropColumn('open_to_group');
        });
    }
};
