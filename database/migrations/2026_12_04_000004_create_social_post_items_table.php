<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_post_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->unsignedSmallInteger('slide_order')->default(1);
            $table->string('slide_type', 32)->default('question');
            $table->foreignId('exam_question_id')->nullable()->constrained('exam_question_tbl')->nullOnDelete();
            $table->foreignId('scenario_group_id')->nullable()->constrained('question_scenario_groups_tbl')->nullOnDelete();
            $table->json('content_snapshot');
            $table->string('rendered_s3_key', 500)->nullable();
            $table->string('rendered_cdn_url', 500)->nullable();
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->timestamps();

            $table->unique(['social_post_id', 'slide_order'], 'uniq_social_post_item_slide');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_post_items');
    }
};
