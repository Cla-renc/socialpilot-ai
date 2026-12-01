<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrendClusterLineage extends Model
{
    protected $fillable = [
        'brand_id',
        'research_job_id',
        'trending_topic_id',
        'target_cluster_id',
        'source_cluster_id',
        'relationship_type',
        'rationale',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function researchJob(): BelongsTo
    {
        return $this->belongsTo(TrendResearchJob::class, 'research_job_id');
    }

    public function trendingTopic(): BelongsTo
    {
        return $this->belongsTo(TrendingTopic::class, 'trending_topic_id');
    }
}
