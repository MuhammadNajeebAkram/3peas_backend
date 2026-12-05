<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->text('access_token_encrypted')->nullable()->change();
            $table->timestamp('disconnected_at')->nullable()->after('last_verified_at');
            $table->string('last_error', 500)->nullable()->after('disconnected_at');
            $table->json('meta_metadata')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('social_media_accounts', function (Blueprint $table) {
            $table->dropColumn(['disconnected_at', 'last_error', 'meta_metadata']);
        });
    }
};
