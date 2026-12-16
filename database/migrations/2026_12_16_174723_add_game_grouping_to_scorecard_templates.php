<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scorecard_templates', function (Blueprint $table): void {
            $table->string('game_key', 64)->nullable()->index();
            $table->foreignId('game_id')->nullable()->constrained()->nullOnDelete();
        });
        $games = DB::table('games')->whereNotNull('bgg_id')->orderBy('id')->get(['id', 'name'])
            ->groupBy(fn (object $game): string => hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', trim($game->name)) ?? '')));
        DB::table('scorecard_templates')->orderBy('id')->chunkById(200, function ($templates) use ($games): void {
            foreach ($templates as $template) {
                $key = hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', trim($template->game_name)) ?? ''));
                DB::table('scorecard_templates')->where('id', $template->id)->update(['game_key' => $key, 'game_id' => $games->get($key)?->first()?->id]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('scorecard_templates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('game_id');
            $table->dropIndex(['game_key']);
            $table->dropColumn('game_key');
        });
    }
};
