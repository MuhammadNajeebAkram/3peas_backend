<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->string('auth_source', 32)->default('meta_oauth')->after('platform');
            $table->index(['auth_source', 'status'], 'idx_social_account_auth_source_status');
        });
    }

    public function down(): void
    {
        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->dropIndex('idx_social_account_auth_source_status');
            $table->dropColumn('auth_source');
        });
    }
};
