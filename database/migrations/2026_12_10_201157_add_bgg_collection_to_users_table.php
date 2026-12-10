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
        Schema::table('users', function (Blueprint $table) {
            $table->string('bgg_username', 100)->nullable();
            $table->string('bgg_collection_status')->default('idle');
            $table->uuid('bgg_import_token')->nullable();
            $table->timestamp('bgg_collection_requested_at')->nullable();
            $table->timestamp('bgg_collection_synced_at')->nullable();
            $table->text('bgg_collection_error')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['bgg_username', 'bgg_collection_status', 'bgg_import_token', 'bgg_collection_requested_at', 'bgg_collection_synced_at', 'bgg_collection_error']);
        });
    }
};
