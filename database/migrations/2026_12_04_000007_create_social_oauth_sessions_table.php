<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_oauth_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('state_hash', 64)->unique('uniq_social_oauth_state_hash');
            $table->foreignId('admin_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('platform_scope', 32)->default('all');
            $table->string('redirect_uri', 500);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->longText('discovered_accounts_encrypted')->nullable();
            $table->timestamp('selection_expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['admin_user_id', 'expires_at'], 'idx_social_oauth_admin_expires');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_oauth_sessions');
    }
};
