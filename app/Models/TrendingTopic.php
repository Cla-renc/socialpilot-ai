<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TrendingTopic extends Model
{
    protected $fillable = [
        'brand_id',
        'research_job_id',
        'cluster_id',
        'title',
        'normalized_title',
        'description',
        'summary',
        'content_angles',
        'content_angle_status',
        'content_angle_error',
        'category',
        'relevance_score',
        'relevance_reason',
        'momentum',
        'momentum_evidence',
        'geographic_market',
        'opportunity_score',
        'score_breakdown',
        'participating_platforms',
        'is_cross_platform',
        'cluster_confidence',
        'reconciliation_action',
        'reconciliation_rationale',
        'merged_from_cluster_ids',
        'split_from_cluster_id',
        'ambiguous_matches',
        'researched_at',
    ];

    protected function casts(): array
    {
        return [
            'relevance_score' => 'integer',
            'opportunity_score' => 'integer',
            'score_breakdown' => 'array',
            'cluster_confidence' => 'integer',
            'is_cross_platform' => 'boolean',
            'participating_platforms' => 'array',
            'merged_from_cluster_ids' => 'array',
            'ambiguous_matches' => 'array',
            'researched_at' => 'datetime',
            'content_angles' => 'array',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function researchJob(): BelongsTo
    {
        return $this->belongsTo(TrendResearchJob::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(TrendTopicSource::class, 'trend_topic_id');
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(TrendFeedback::class, 'trend_topic_id');
    }

    public function recommendation(): HasOne
    {
        return $this->hasOne(TrendRecommendation::class, 'trend_topic_id');
    }

    public function lineages(): HasMany
    {
        return $this->hasMany(TrendClusterLineage::class, 'trending_topic_id');
    }
}
