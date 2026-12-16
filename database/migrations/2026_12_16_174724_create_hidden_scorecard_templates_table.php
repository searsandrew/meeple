<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hidden_scorecard_templates', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scorecard_template_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['user_id', 'scorecard_template_id']);
            $table->index('scorecard_template_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hidden_scorecard_templates');
    }
};
