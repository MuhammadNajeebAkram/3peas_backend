<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_post_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->foreignId('social_media_account_id')->constrained('social_media_accounts')->restrictOnDelete();
            $table->string('platform', 32);
            $table->string('idempotency_key', 128)->unique();
            $table->string('status', 32)->default('pending');
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->string('external_post_id', 128)->nullable();
            $table->string('external_container_id', 128)->nullable();
            $table->string('permalink', 500)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['social_post_id', 'social_media_account_id'], 'uniq_social_post_account_pub');
            $table->index(['status', 'platform'], 'idx_social_pub_status_platform');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_post_publications');
    }
};
