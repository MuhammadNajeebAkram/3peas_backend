<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->string('format', 32);
            $table->foreignId('template_id')->constrained('social_post_templates')->restrictOnDelete();
            $table->string('language_mode', 16)->default('en');
            $table->text('caption_fb')->nullable();
            $table->text('caption_ig')->nullable();
            $table->text('hashtags')->nullable();
            $table->string('status', 32)->default('draft');
            $table->timestamp('scheduled_at_utc')->nullable();
            $table->string('scheduled_timezone', 64)->default('Asia/Karachi');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at_utc'], 'idx_social_posts_status_schedule');
            $table->index('created_by', 'idx_social_posts_created_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
    }
};
