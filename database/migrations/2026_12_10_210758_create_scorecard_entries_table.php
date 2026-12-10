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
        Schema::create('scorecard_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scorecard_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('scores')->nullable();
            $table->unsignedInteger('tie_value')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->unique(['scorecard_id', 'user_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('scorecard_entries');
    }
};
