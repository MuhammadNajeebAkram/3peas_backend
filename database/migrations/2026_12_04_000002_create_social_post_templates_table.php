<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_post_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 64)->unique();
            $table->string('format', 32);
            $table->string('aspect_ratio', 16)->default('1:1');
            $table->unsignedSmallInteger('width')->default(1080);
            $table->unsignedSmallInteger('height')->default(1080);
            $table->json('theme_config')->nullable();
            $table->json('layout_schema')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['format', 'is_active'], 'idx_social_template_format_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_post_templates');
    }
};
