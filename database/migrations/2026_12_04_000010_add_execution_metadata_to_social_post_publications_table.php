<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_post_publications', function (Blueprint $table) {
            $table->timestamp('last_attempt_at')->nullable()->after('attempt_count');
            $table->boolean('is_permanent_failure')->default(false)->after('error_message');
            $table->json('execution_metadata')->nullable()->after('is_permanent_failure');
            $table->timestamp('reconciled_at')->nullable()->after('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('social_post_publications', function (Blueprint $table) {
            $table->dropColumn([
                'last_attempt_at',
                'is_permanent_failure',
                'execution_metadata',
                'reconciled_at',
            ]);
        });
    }
};
