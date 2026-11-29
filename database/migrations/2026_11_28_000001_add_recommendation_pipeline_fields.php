<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add recommendation_id to brand_content_drafts with unique index for duplicate protection
        if (Schema::hasTable('brand_content_drafts') && ! Schema::hasColumn('brand_content_drafts', 'recommendation_id')) {
            Schema::table('brand_content_drafts', function (Blueprint $table) {
                $table->foreignId('recommendation_id')
                    ->nullable()
                    ->after('brand_id')
                    ->constrained('trend_recommendations')
                    ->nullOnDelete();

                $table->unique('recommendation_id', 'uniq_drafts_recommendation_id');
            });
        }

        // 2. Add promoted_draft_id to trend_recommendations for fast bidirectional lookup
        if (Schema::hasTable('trend_recommendations') && ! Schema::hasColumn('trend_recommendations', 'promoted_draft_id')) {
            Schema::table('trend_recommendations', function (Blueprint $table) {
                $table->foreignId('promoted_draft_id')
                    ->nullable()
                    ->after('status')
                    ->constrained('brand_content_drafts')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('trend_recommendations') && Schema::hasColumn('trend_recommendations', 'promoted_draft_id')) {
            Schema::table('trend_recommendations', function (Blueprint $table) {
                $table->dropForeign(['promoted_draft_id']);
                $table->dropColumn('promoted_draft_id');
            });
        }

        if (Schema::hasTable('brand_content_drafts') && Schema::hasColumn('brand_content_drafts', 'recommendation_id')) {
            Schema::table('brand_content_drafts', function (Blueprint $table) {
                $table->dropForeign(['recommendation_id']);
                $table->dropUnique('uniq_drafts_recommendation_id');
                $table->dropColumn('recommendation_id');
            });
        }
    }
};
