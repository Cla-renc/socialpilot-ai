<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('scheduled_posts', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->after('metadata');
            $table->string('request_hash', 64)->nullable()->after('idempotency_key');

            $table->unique(['brand_id', 'idempotency_key'], 'uk_scheduled_posts_brand_idempotency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('scheduled_posts', function (Blueprint $table) {
            $table->dropUnique('uk_scheduled_posts_brand_idempotency');
            $table->dropColumn(['idempotency_key', 'request_hash']);
        });
    }
};
