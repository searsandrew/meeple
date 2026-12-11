<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table): void {
            $table->unsignedBigInteger('bgg_id')->nullable()->change();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name_key', 64)->nullable();
            $table->unique(['owner_id', 'name_key']);
        });
        Schema::table('game_user', function (Blueprint $table): void {
            $table->boolean('manually_owned')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('games')->whereNull('bgg_id')->exists()) {
            throw new RuntimeException('Remove or migrate local games before rolling back local library support.');
        }
        Schema::table('game_user', function (Blueprint $table): void {
            $table->dropColumn('manually_owned');
        });
        Schema::table('games', function (Blueprint $table): void {
            $table->dropUnique(['owner_id', 'name_key']);
            $table->dropForeign(['owner_id']);
            $table->dropColumn(['owner_id', 'name_key']);
            $table->unsignedBigInteger('bgg_id')->nullable(false)->change();
        });
    }
};
