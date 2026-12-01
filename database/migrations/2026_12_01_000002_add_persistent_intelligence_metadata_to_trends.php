<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trending_topics', function (Blueprint $table) {
            $table->json('score_breakdown')->nullable()->after('opportunity_score');
            $table->string('reconciliation_action', 32)->nullable()->after('cluster_confidence');
            $table->text('reconciliation_rationale')->nullable()->after('reconciliation_action');
            $table->json('merged_from_cluster_ids')->nullable()->after('reconciliation_rationale');
            $table->string('split_from_cluster_id', 64)->nullable()->after('merged_from_cluster_ids')->index();
            $table->json('ambiguous_matches')->nullable()->after('split_from_cluster_id');
        });

        Schema::create('trend_cluster_lineages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignId('research_job_id')->nullable()->constrained('trend_research_jobs')->nullOnDelete();
            $table->foreignId('trending_topic_id')->nullable()->constrained('trending_topics')->nullOnDelete();
            $table->string('target_cluster_id', 64);
            $table->string('source_cluster_id', 64);
            $table->string('relationship_type', 16); // 'merge' or 'split'
            $table->text('rationale')->nullable();
            $table->timestamps();

            $table->unique(
                ['brand_id', 'target_cluster_id', 'source_cluster_id', 'relationship_type'],
                'trend_cluster_lineages_unique'
            );
            $table->index(['brand_id', 'target_cluster_id'], 'trend_cluster_lineages_brand_target_idx');
            $table->index(['brand_id', 'source_cluster_id'], 'trend_cluster_lineages_brand_source_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trend_cluster_lineages');

        Schema::table('trending_topics', function (Blueprint $table) {
            $table->dropIndex(['split_from_cluster_id']);
            $table->dropColumn([
                'score_breakdown',
                'reconciliation_action',
                'reconciliation_rationale',
                'merged_from_cluster_ids',
                'split_from_cluster_id',
                'ambiguous_matches',
            ]);
        });
    }
};
