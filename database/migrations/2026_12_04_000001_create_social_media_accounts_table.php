<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_media_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 32);
            $table->string('account_name', 150);
            $table->string('external_account_id', 100);
            $table->string('linked_page_id', 100)->nullable();
            $table->text('access_token_encrypted');
            $table->string('token_type', 50)->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->json('scopes')->nullable();
            $table->string('status', 32)->default('active');
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->unique(['platform', 'external_account_id'], 'uniq_social_account_platform_ext');
            $table->index(['status', 'platform'], 'idx_social_account_status_platform');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_media_accounts');
    }
};
