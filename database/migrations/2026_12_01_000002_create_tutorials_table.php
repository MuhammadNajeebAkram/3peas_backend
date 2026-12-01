<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutorials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tutorial_category_id')
                ->constrained('tutorial_categories')
                ->restrictOnDelete();
            $table->string('title', 200);
            $table->text('short_description')->nullable();
            $table->string('youtube_url', 500);
            $table->string('youtube_video_id', 16)->index();
            $table->string('custom_thumbnail_url', 500)->nullable();
            $table->string('language', 20)->default('en')->index();
            $table->string('duration', 32)->nullable();
            $table->boolean('is_featured')->default(false)->index();
            $table->boolean('is_published')->default(false)->index();
            $table->unsignedInteger('display_order')->default(0)->index();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(['is_published', 'display_order']);
            $table->index(['tutorial_category_id', 'is_published']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tutorials');
    }
};
