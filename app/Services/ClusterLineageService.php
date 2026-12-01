<?php

namespace App\Services;

use App\Models\TrendClusterLineage;
use App\Models\TrendingTopic;
use InvalidArgumentException;

class ClusterLineageService
{
    /**
     * Record merge and split lineage edges for a persisted TrendingTopic.
     *
     * Enforces brand isolation, rejects self-references and circular lineage,
     * and handles repeated persistence idempotently without deleting history.
     *
     * @param  array<int, string>  $mergedFromClusterIds
     */
    public function recordTopicLineage(
        TrendingTopic $topic,
        array $mergedFromClusterIds = [],
        ?string $splitFromClusterId = null,
        ?string $rationale = null,
    ): void {
        $clusterId = is_string($topic->cluster_id) ? trim($topic->cluster_id) : '';
        if ($clusterId === '') {
            return;
        }

        $cleanMerged = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => trim((string) $id), $mergedFromClusterIds),
            static fn (string $id): bool => $id !== '',
        )));

        foreach ($cleanMerged as $sourceClusterId) {
            $this->recordEdge(
                brandId: (int) $topic->brand_id,
                targetClusterId: $clusterId,
                sourceClusterId: $sourceClusterId,
                relationshipType: 'merge',
                researchJobId: (int) $topic->research_job_id,
                trendingTopicId: (int) $topic->id,
                rationale: $rationale,
            );
        }

        $cleanSplitFrom = is_string($splitFromClusterId) ? trim($splitFromClusterId) : '';
        if ($cleanSplitFrom !== '') {
            $this->recordEdge(
                brandId: (int) $topic->brand_id,
                targetClusterId: $clusterId,
                sourceClusterId: $cleanSplitFrom,
                relationshipType: 'split',
                researchJobId: (int) $topic->research_job_id,
                trendingTopicId: (int) $topic->id,
                rationale: $rationale,
            );
        }
    }

    /**
     * Record a single brand-scoped directed lineage edge (source_cluster_id -> target_cluster_id).
     */
    public function recordEdge(
        int $brandId,
        string $targetClusterId,
        string $sourceClusterId,
        string $relationshipType,
        ?int $researchJobId = null,
        ?int $trendingTopicId = null,
        ?string $rationale = null,
    ): TrendClusterLineage {
        $target = trim($targetClusterId);
        $source = trim($sourceClusterId);

        if ($target === '' || $source === '') {
            throw new InvalidArgumentException('Cluster lineage requires non-empty source and target cluster IDs.');
        }

        if (! in_array($relationshipType, ['merge', 'split'], true)) {
            throw new InvalidArgumentException("Unsupported lineage relationship type: {$relationshipType}");
        }

        if ($target === $source) {
            throw new InvalidArgumentException("Self-referential cluster lineage rejected for cluster '{$target}'.");
        }

        if ($this->wouldCreateCycle($brandId, $source, $target)) {
            throw new InvalidArgumentException(
                "Circular cluster lineage rejected: '{$source}' -> '{$target}' creates a cycle for brand {$brandId}."
            );
        }

        return TrendClusterLineage::query()->firstOrCreate(
            [
                'brand_id' => $brandId,
                'target_cluster_id' => $target,
                'source_cluster_id' => $source,
                'relationship_type' => $relationshipType,
            ],
            [
                'research_job_id' => $researchJobId,
                'trending_topic_id' => $trendingTopicId,
                'rationale' => $rationale,
            ],
        );
    }

    /**
     * Returns true if targetClusterId can already reach sourceClusterId in the brand's lineage graph.
     */
    public function wouldCreateCycle(int $brandId, string $sourceClusterId, string $targetClusterId): bool
    {
        $visited = [];
        $queue = [$targetClusterId];
        $maxVisited = 500;

        while ($queue !== [] && count($visited) < $maxVisited) {
            $current = array_shift($queue);
            if ($current === $sourceClusterId) {
                return true;
            }
            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;

            $nextTargets = TrendClusterLineage::query()
                ->where('brand_id', $brandId)
                ->where('source_cluster_id', $current)
                ->pluck('target_cluster_id')
                ->all();

            foreach ($nextTargets as $next) {
                if ($next === $sourceClusterId) {
                    return true;
                }
                if (! isset($visited[$next])) {
                    $queue[] = $next;
                }
            }
        }

        return false;
    }

    /**
     * Sanitize and normalize score_breakdown while preserving null/missing values and measured vs heuristic separation.
     *
     * @param  array<string, mixed>|null  $breakdown
     * @return array<string, mixed>|null
     */
    public static function sanitizeScoreBreakdown(?array $breakdown): ?array
    {
        if ($breakdown === null) {
            return null;
        }

        $measured = is_array($breakdown['measured'] ?? null) ? $breakdown['measured'] : [];
        $heuristic = is_array($breakdown['heuristic'] ?? null) ? $breakdown['heuristic'] : [];

        return [
            'final_score' => isset($breakdown['final_score']) ? (int) $breakdown['final_score'] : null,
            'measured' => [
                'distinct_source_count' => array_key_exists('distinct_source_count', $measured) && $measured['distinct_source_count'] !== null
                    ? (int) $measured['distinct_source_count']
                    : null,
                'platform_count' => array_key_exists('platform_count', $measured) && $measured['platform_count'] !== null
                    ? (int) $measured['platform_count']
                    : null,
                'evidence_count' => array_key_exists('evidence_count', $measured) && $measured['evidence_count'] !== null
                    ? (int) $measured['evidence_count']
                    : null,
                'is_cross_platform' => array_key_exists('is_cross_platform', $measured) && $measured['is_cross_platform'] !== null
                    ? (bool) $measured['is_cross_platform']
                    : null,
                'age_days' => array_key_exists('age_days', $measured) && $measured['age_days'] !== null
                    ? (float) $measured['age_days']
                    : null,
                'has_engagement_metrics' => array_key_exists('has_engagement_metrics', $measured) && $measured['has_engagement_metrics'] !== null
                    ? (bool) $measured['has_engagement_metrics']
                    : null,
                'observed_metric_units' => is_array($measured['observed_metric_units'] ?? null)
                    ? $measured['observed_metric_units']
                    : [],
            ],
            'heuristic' => [
                'relevance_score' => array_key_exists('relevance_score', $heuristic) && $heuristic['relevance_score'] !== null
                    ? (int) $heuristic['relevance_score']
                    : null,
                'relevance_weight' => array_key_exists('relevance_weight', $heuristic) && $heuristic['relevance_weight'] !== null
                    ? (float) $heuristic['relevance_weight']
                    : null,
                'timeliness_score' => array_key_exists('timeliness_score', $heuristic) && $heuristic['timeliness_score'] !== null
                    ? (float) $heuristic['timeliness_score']
                    : null,
                'timeliness_basis' => $heuristic['timeliness_basis'] ?? null,
                'timeliness_weight' => array_key_exists('timeliness_weight', $heuristic) && $heuristic['timeliness_weight'] !== null
                    ? (float) $heuristic['timeliness_weight']
                    : null,
                'source_quality_score' => array_key_exists('source_quality_score', $heuristic) && $heuristic['source_quality_score'] !== null
                    ? (float) $heuristic['source_quality_score']
                    : null,
                'source_quality_weight' => array_key_exists('source_quality_weight', $heuristic) && $heuristic['source_quality_weight'] !== null
                    ? (float) $heuristic['source_quality_weight']
                    : null,
                'geographic_score' => array_key_exists('geographic_score', $heuristic) && $heuristic['geographic_score'] !== null
                    ? (float) $heuristic['geographic_score']
                    : null,
                'geographic_weight' => array_key_exists('geographic_weight', $heuristic) && $heuristic['geographic_weight'] !== null
                    ? (float) $heuristic['geographic_weight']
                    : null,
                'cross_platform_weight' => array_key_exists('cross_platform_weight', $heuristic) && $heuristic['cross_platform_weight'] !== null
                    ? (float) $heuristic['cross_platform_weight']
                    : null,
                'momentum_adjustment' => array_key_exists('momentum_adjustment', $heuristic) && $heuristic['momentum_adjustment'] !== null
                    ? (int) $heuristic['momentum_adjustment']
                    : null,
            ],
            'notes' => array_values(array_map('strval', is_array($breakdown['notes'] ?? null) ? $breakdown['notes'] : [])),
        ];
    }
}
