<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scorecard_templates', function (Blueprint $table) {
            $table->dropForeign(['group_id']);
            $table->unsignedBigInteger('group_id')->nullable()->change();
            $table->foreign('group_id')->references('id')->on('groups')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('source_id')->nullable()->constrained('scorecard_templates')->nullOnDelete();
            $table->string('game_name')->default('')->index();
            $table->text('description')->nullable();
            $table->timestamp('published_at')->nullable()->index();
            $table->unsignedInteger('revision')->default(1);
        });
        DB::table('scorecard_templates')->orderBy('id')->chunkById(100, function ($templates) {
            foreach ($templates as $template) {
                $definition = json_decode($template->definition, true);
                DB::table('scorecard_templates')->where('id', $template->id)->update([
                    'game_name' => $definition['gameName'] ?? '',
                    'user_id' => DB::table('groups')->where('id', $template->group_id)->value('owner_id'),
                ]);
            }
        });
        Schema::table('scorecard_entries', function (Blueprint $table) {
            $table->json('inputs')->nullable();
        });
        Schema::create('scorecard_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scorecard_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->timestamps();
            $table->unique(['scorecard_template_id', 'user_id']);
        });
        Schema::create('scorecard_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scorecard_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['scorecard_template_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scorecard_comments');
        Schema::dropIfExists('scorecard_ratings');
        Schema::table('scorecard_entries', fn (Blueprint $table) => $table->dropColumn('inputs'));
        Schema::table('scorecard_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_id');
            $table->dropConstrainedForeignId('user_id');
            $table->dropIndex(['game_name']);
            $table->dropIndex(['published_at']);
            $table->dropColumn(['game_name', 'description', 'published_at', 'revision']);
        });
    }
};
