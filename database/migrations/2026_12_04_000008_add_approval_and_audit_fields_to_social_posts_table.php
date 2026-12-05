<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_posts', function (Blueprint $table) {
            $table->foreignId('submitted_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            $table->foreignId('rejected_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            $table->text('rejection_reason')->nullable()->after('rejected_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            $table->string('approved_content_hash', 64)->nullable()->after('rejection_reason');
        });

        Schema::table('social_post_publications', function (Blueprint $table) {
            $table->timestamp('scheduled_at_utc')->nullable()->after('status');
            $table->timestamp('cancelled_at')->nullable()->after('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('social_post_publications', function (Blueprint $table) {
            $table->dropColumn(['scheduled_at_utc', 'cancelled_at']);
        });

        Schema::table('social_posts', function (Blueprint $table) {
            $table->dropForeign(['submitted_by']);
            $table->dropForeign(['rejected_by']);
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn([
                'submitted_by',
                'submitted_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'cancelled_by',
                'approved_content_hash',
            ]);
        });
    }
};
