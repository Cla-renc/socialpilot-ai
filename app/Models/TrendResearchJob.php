<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrendResearchJob extends Model
{
    protected $fillable = [
        'user_id',
        'brand_id',
        'status',
        'result_state',
        'attempts',
        'criteria_hash',
        'filters',
        'source_status',
        'result_meta',
        'discovered_topic_count',
        'provider_summary',
        'error_message',
        'started_at',
        'last_heartbeat_at',
        'lease_expires_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'filters' => 'array',
            'source_status' => 'array',
            'result_meta' => 'array',
            'discovered_topic_count' => 'integer',
            'provider_summary' => 'array',
            'started_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'queued' => 'Waiting to be processed',
            'running' => 'Currently processing',
            'completed' => 'Completed successfully',
            'partial' => 'Completed with source limitations',
            'failed' => $this->result_state === 'timed_out' ? 'Timed out' : 'Failed',
            default => ucfirst((string) $this->status),
        };
    }

    public function isStale(int $fallbackLeaseSeconds = 120): bool
    {
        if ($this->status !== 'running') {
            return false;
        }

        if ($this->lease_expires_at !== null) {
            return $this->lease_expires_at->isPast();
        }

        return $this->started_at !== null && $this->started_at->lt(now()->subSeconds($fallbackLeaseSeconds));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function topics(): HasMany
    {
        return $this->hasMany(TrendingTopic::class, 'research_job_id');
    }
}
