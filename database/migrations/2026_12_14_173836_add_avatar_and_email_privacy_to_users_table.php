<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('avatar_source', 20)->default('auto');
            $table->unsignedInteger('avatar_revision')->default(0);
            $table->string('avatar_identifier', 100)->nullable();
            $table->string('avatar_upload_path')->nullable();
            $table->boolean('share_email_with_friends')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['avatar_source', 'avatar_revision', 'avatar_identifier', 'avatar_upload_path', 'share_email_with_friends']);
        });
    }
};
