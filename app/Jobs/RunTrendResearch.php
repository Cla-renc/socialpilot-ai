<?php

namespace App\Jobs;

use App\Models\TrendFeedback;
use App\Models\TrendingTopic;
use App\Models\TrendRecommendation;
use App\Models\TrendResearchJob as TrendResearchRecord;
use App\Models\TrendSource;
use App\Models\TrendTopicSource;
use App\Services\ClusterLineageService;
use App\Services\TrendResearchProcessor;
use App\Services\TrendUrlNormalizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class RunTrendResearch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 90;

    public function __construct(public readonly int $researchJobId) {}

    /**
     * @throws ConnectionException|RequestException
     */
    public function handle(): void
    {
        $claimed = app(TrendResearchProcessor::class)->claimSpecificJob($this->researchJobId);
        if (! $claimed) {
            return;
        }

        $this->executeClaimed($claimed);
    }

    /**
     * Execute a research job that has already been atomically claimed by TrendResearchProcessor.
     *
     * @throws ConnectionException|RequestException
     */
    public function executeClaimed(TrendResearchRecord $research, ?int $httpTimeoutSeconds = null): void
    {
        $research->loadMissing(['brand.settings']);
        $engineUrl = trim((string) (config('services.trends.engine_url') ?: config('services.ai.engine_url', 'http://127.0.0.1:8080')));
        $internalToken = trim((string) (config('services.trends.internal_token') ?: config('services.ai.internal_token', '')));

        if ($engineUrl === '' || $internalToken === '') {
            throw new RuntimeException('Trend research engine is not configured.');
        }

        $effectiveHttpTimeout = max(5, min(45, $httpTimeoutSeconds ?? 45));

        $research->update([
            'last_heartbeat_at' => now(),
            'error_message' => null,
        ]);

        $brand = $research->brand;
        $response = Http::acceptJson()
            ->withToken($internalToken)
            ->connectTimeout(5)
            ->timeout($effectiveHttpTimeout)
            ->post(rtrim($engineUrl, '/').'/internal/v1/research', [
                'research_id' => $research->id,
                'brand'       => [
                    'id'                 => $brand->id,
                    'name'               => $brand->name,
                    'industry'           => $brand->industry,
                    'niche'              => $brand->niche,
                    'category'           => $brand->category ?? null,
                    'description'        => $brand->description ?? null,
                    'audience'           => $brand->audience,
                    'audience_interests' => $brand->audience_interests,
                    'region'             => $brand->region,
                    'language'           => $brand->language,
                    'tone'               => $brand->tone,
                    'settings'           => $brand->settings?->only([
                        'brand_voice',
                        'writing_style',
                        'brand_keywords',
                        'content_formats',
                        'marketing_objectives',
                        'content_preferences',
                    ]) ?? [],
                    'trend_feedback' => TrendFeedback::query()
                        ->where('user_id', $research->user_id)
                        ->whereHas('topic', fn ($query) => $query->where('brand_id', $brand->id))
                        ->with('topic:id,title')
                        ->latest('updated_at')
                        ->limit(50)
                        ->get()
                        ->map(fn (TrendFeedback $feedback): array => [
                            'feedback' => $feedback->feedback_type,
                            'title'    => $feedback->topic?->title,
                        ])
                        ->values()
                        ->all(),
                    'historical_topics' => TrendingTopic::query()
                        ->where('brand_id', $brand->id)
                        ->where('research_job_id', '!=', $research->id)
                        ->withCount('sources')
                        ->latest('researched_at')
                        ->limit(100)
                        ->get()
                        ->map(fn (TrendingTopic $historical): array => [
                            'id'                      => $historical->id,
                            'cluster_id'              => $historical->cluster_id,
                            'title'                   => $historical->title,
                            'normalized_title'        => $historical->normalized_title,
                            'relevance_score'         => $historical->relevance_score,
                            'opportunity_score'       => $historical->opportunity_score,
                            'momentum'                => $historical->momentum,
                            'category'                => $historical->category,
                            'participating_platforms' => $historical->participating_platforms ?? [],
                            'is_cross_platform'       => (bool) $historical->is_cross_platform,
                            'researched_at'           => $historical->researched_at?->toIso8601String(),
                            'source_count'            => $historical->sources_count ?? 1,
                        ])
                        ->values()
                        ->all(),
                ],
                'filters' => array_merge($research->filters, [
                    'rss_feeds'          => array_values(config('services.trends.rss_feeds', [])),
                    'min_relevance_score' => (int) config('services.trends.min_relevance_score', 25),
                    'correlation_id'     => 'research-'.$research->id,
                ]),
            ]);

        $response->throw();
        $payload   = $response->json();
        $validated = Validator::make($payload, [
            'topics'                           => ['present', 'array', 'max:100'],
            'topics.*.title'                   => ['required', 'string', 'max:255'],
            'topics.*.description'             => ['nullable', 'string', 'max:5000'],
            'topics.*.summary'                 => ['nullable', 'string', 'max:10000'],
            'topics.*.content_angles'          => ['nullable', 'array', 'max:10'],
            'topics.*.content_angles.*'        => ['string', 'max:1000'],
            'topics.*.content_angle_status'    => ['nullable', 'string', 'in:disabled,configuration_required,completed,no_suggestions,failed'],
            'topics.*.content_angle_error'     => ['nullable', 'string', 'max:1000'],
            'topics.*.category'                => ['nullable', 'string', 'max:80'],
            'topics.*.relevance_score'         => ['required', 'integer', 'between:0,100'],
            'topics.*.relevance_reason'        => ['required', 'string', 'max:5000'],
            'topics.*.momentum'                => ['nullable', 'string', 'in:emerging,growing,established,declining,time_sensitive,evergreen'],
            'topics.*.momentum_evidence'       => ['nullable', 'string', 'max:5000'],
            'topics.*.lifecycle_status'        => ['nullable', 'string', 'in:emerging,growing,stable,declining,expired,insufficient_history'],
            'topics.*.lifecycle_evidence'      => ['nullable', 'string', 'max:5000'],
            'topics.*.geographic_market'       => ['nullable', 'string', 'max:128'],
            'topics.*.opportunity_score'       => ['required', 'integer', 'between:0,100'],
            'topics.*.score_breakdown'         => ['nullable', 'array'],
            'topics.*.score_breakdown.final_score' => ['required_with:topics.*.score_breakdown', 'integer', 'between:0,100'],
            'topics.*.score_breakdown.measured' => ['required_with:topics.*.score_breakdown', 'array'],
            'topics.*.score_breakdown.measured.distinct_source_count' => ['nullable', 'integer', 'min:0'],
            'topics.*.score_breakdown.measured.platform_count' => ['nullable', 'integer', 'min:0'],
            'topics.*.score_breakdown.measured.evidence_count' => ['nullable', 'integer', 'min:0'],
            'topics.*.score_breakdown.measured.is_cross_platform' => ['nullable', 'boolean'],
            'topics.*.score_breakdown.measured.age_days' => ['nullable', 'numeric', 'min:0'],
            'topics.*.score_breakdown.measured.has_engagement_metrics' => ['nullable', 'boolean'],
            'topics.*.score_breakdown.measured.observed_metric_units' => ['nullable', 'array'],
            'topics.*.score_breakdown.heuristic' => ['required_with:topics.*.score_breakdown', 'array'],
            'topics.*.score_breakdown.heuristic.relevance_score' => ['nullable', 'integer', 'between:0,100'],
            'topics.*.score_breakdown.heuristic.relevance_weight' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.timeliness_score' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.timeliness_basis' => ['nullable', 'string', 'max:128'],
            'topics.*.score_breakdown.heuristic.timeliness_weight' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.source_quality_score' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.source_quality_weight' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.geographic_score' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.geographic_weight' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.cross_platform_weight' => ['nullable', 'numeric'],
            'topics.*.score_breakdown.heuristic.momentum_adjustment' => ['nullable', 'integer'],
            'topics.*.score_breakdown.notes'   => ['nullable', 'array'],
            'topics.*.score_breakdown.notes.*' => ['string', 'max:500'],
            'topics.*.cluster_id'              => ['nullable', 'string', 'max:64'],
            'topics.*.participating_platforms' => ['nullable', 'array'],
            'topics.*.distinct_source_count'   => ['nullable', 'integer', 'min:0'],
            'topics.*.is_cross_platform'       => ['nullable', 'boolean'],
            'topics.*.cluster_confidence'      => ['nullable', 'numeric'],
            'topics.*.reconciliation_action'   => ['nullable', 'string', 'max:32'],
            'topics.*.reconciliation_rationale' => ['nullable', 'string', 'max:1000'],
            'topics.*.merged_from_cluster_ids' => ['nullable', 'array'],
            'topics.*.merged_from_cluster_ids.*' => ['string', 'max:64'],
            'topics.*.split_from_cluster_id'   => ['nullable', 'string', 'max:64'],
            'topics.*.ambiguous_matches'       => ['nullable', 'array', 'max:20'],
            'topics.*.ambiguous_matches.*.candidate_cluster_id' => ['required_with:topics.*.ambiguous_matches', 'string', 'max:64'],
            'topics.*.ambiguous_matches.*.similarity' => ['required_with:topics.*.ambiguous_matches', 'numeric', 'between:0,1'],
            'topics.*.ambiguous_matches.*.reason' => ['nullable', 'string', 'max:500'],
            'topics.*.recommendation'          => ['nullable', 'array'],
            'topics.*.sources'                 => ['required', 'array', 'min:1'],
            'topics.*.sources.*.source_key'    => ['required', 'string', 'max:80'],
            'topics.*.sources.*.source_name'   => ['required', 'string', 'max:255'],
            'topics.*.sources.*.source_item_id' => ['nullable', 'string', 'max:255'],
            'topics.*.sources.*.title'         => ['required', 'string', 'max:500'],
            'topics.*.sources.*.url'           => ['required', 'url', 'max:2048'],
            'topics.*.sources.*.published_at'  => ['nullable', 'date'],
            'topics.*.sources.*.collected_at'  => ['nullable', 'date'],
            'topics.*.sources.*.provider_execution_id' => ['nullable', 'string', 'max:128'],
            'topics.*.sources.*.summary'       => ['nullable', 'string', 'max:5000'],
            'topics.*.sources.*.evidence'      => ['nullable', 'string', 'max:5000'],
            'topics.*.sources.*.metrics'       => ['nullable', 'array'],
            'topics.*.sources.*.metric_units'  => ['nullable', 'array'],
            'sources'                          => ['required', 'array'],
            'sources.*.source_key'             => ['required', 'string', 'max:80'],
            'sources.*.provider_id'            => ['nullable', 'string', 'max:80'],
            'sources.*.source_name'            => ['nullable', 'string', 'max:255'],
            'sources.*.correlation_id'         => ['nullable', 'string', 'max:128'],
            'sources.*.started_at'             => ['nullable', 'date'],
            'sources.*.completed_at'           => ['nullable', 'date'],
            'sources.*.duration_ms'            => ['nullable', 'numeric', 'min:0'],
            'sources.*.status'                 => ['required', 'string', 'in:ready,success,succeeded,succeeded_empty,partial,error,failed,timed_out,configuration_required,authorization_required,restricted,not_implemented,unsupported'],
            'sources.*.execution_status'       => ['nullable', 'string', 'max:40'],
            'sources.*.execution_attempted'    => ['nullable', 'boolean'],
            'sources.*.live_or_mocked'         => ['nullable', 'string', 'max:32'],
            'sources.*.configuration_status'   => ['nullable', 'string', 'max:40'],
            'sources.*.authorization_status'   => ['nullable', 'string', 'max:40'],
            'sources.*.error_category'         => ['nullable', 'string', 'max:64'],
            'sources.*.sanitized_error'        => ['nullable', 'string', 'max:1000'],
            'sources.*.message'                => ['nullable', 'string', 'max:1000'],
            'sources.*.result_count'           => ['nullable', 'integer', 'min:0'],
            'sources.*.feed_outcomes'          => ['nullable', 'array'],
            'result_state'                     => ['nullable', 'string', 'in:success,no_relevant_topics,all_sources_unavailable,configuration_required'],
            'filtered_out_count'               => ['nullable', 'integer', 'min:0'],
            'min_relevance_score'              => ['nullable', 'integer', 'between:0,100'],
            'clusters'                         => ['nullable', 'array'],
            'cross_platform_count'             => ['nullable', 'integer', 'min:0'],
            'recommendations'                  => ['nullable', 'array'],
        ])->validate();

        $sourceStatuses   = $validated['sources'];
        $successfulSources = collect($sourceStatuses)
            ->whereIn('status', ['ready', 'success', 'succeeded', 'succeeded_empty', 'partial'])
            ->count();

        // ── Update TrendSource registry ───────────────────────────────────────
        foreach ($sourceStatuses as $sourceStatus) {
            $source = TrendSource::query()->firstOrCreate(
                ['source_key' => $sourceStatus['source_key']],
                [
                    'name'              => $sourceStatus['source_name'] ?? Str::headline($sourceStatus['source_key']),
                    'type'              => $sourceStatus['source_key'],
                    'connection_status' => 'configuration_required',
                ],
            );
            $statusValue = $sourceStatus['status'];
            if ($source && in_array($statusValue, ['error', 'failed', 'timed_out'], true)) {
                $source->update([
                    'connection_status' => 'error',
                    'last_error'        => $sourceStatus['message'] ?? null,
                ]);
            } elseif ($source && in_array($statusValue, ['configuration_required', 'authorization_required', 'restricted', 'unsupported', 'not_implemented'], true)) {
                $source->update([
                    'connection_status' => $statusValue === 'not_implemented' ? 'unsupported' : $statusValue,
                    'last_error'        => $sourceStatus['message'] ?? null,
                ]);
            } elseif ($source && in_array($statusValue, ['success', 'succeeded', 'succeeded_empty', 'partial'], true)) {
                $source->update([
                    'connection_status'           => 'ready',
                    'last_successful_research_at' => now(),
                    'last_error'                  => null,
                ]);
            }
        }

        // ── Derive result_state: prefer value from FastAPI; derive locally as fallback ──
        $resultState = $validated['result_state'] ?? null;
        if ($resultState === null) {
            $allConfigRequired = collect($sourceStatuses)->every(
                fn (array $s): bool => in_array($s['status'], ['configuration_required', 'authorization_required', 'restricted', 'not_implemented', 'unsupported'], true)
            );
            $resultState = match (true) {
                $allConfigRequired              => 'configuration_required',
                $successfulSources === 0        => 'all_sources_unavailable',
                count($validated['topics']) === 0 => 'no_relevant_topics',
                default                         => 'success',
            };
        }

        // ── Build result_meta preserving zero values explicitly ───────────────
        $resultMeta = [];
        if (isset($validated['filtered_out_count'])) {
            $resultMeta['filtered_out_count'] = (int) $validated['filtered_out_count'];
        }
        if (isset($validated['min_relevance_score'])) {
            $resultMeta['min_relevance_score'] = (int) $validated['min_relevance_score'];
        }

        // ── When all sources are unavailable, fail the job immediately ────────
        if ($successfulSources === 0) {
            $messages = collect($sourceStatuses)->pluck('message')->filter()->implode(' ');
            // Persist source_status, result_state, and provider_summary before failing
            $research->update([
                'source_status'    => $sourceStatuses,
                'result_state'     => $resultState,
                'result_meta'      => $resultMeta ?: null,
                'provider_summary' => $this->buildProviderSummary($research->filters['sources'] ?? [], $sourceStatuses),
            ]);
            throw new RuntimeException($messages ?: 'No configured research source returned results.');
        }

        // ── Persist topics and sources ────────────────────────────────────────
        $lineageService = app(ClusterLineageService::class);
        foreach ($validated['topics'] as $topicData) {
            $title     = Str::squish($topicData['title']);
            $normalized = Str::lower($title);
            $mergedFromIds = array_values(array_unique(array_filter($topicData['merged_from_cluster_ids'] ?? [])));
            $splitFromId = ! empty($topicData['split_from_cluster_id']) ? (string) $topicData['split_from_cluster_id'] : null;
            $ambiguousMatches = ! empty($topicData['ambiguous_matches']) ? array_values($topicData['ambiguous_matches']) : null;
            $scoreBreakdown = ClusterLineageService::sanitizeScoreBreakdown($topicData['score_breakdown'] ?? null);

            $topic = DB::transaction(function () use (
                $research,
                $topicData,
                $title,
                $normalized,
                $mergedFromIds,
                $splitFromId,
                $ambiguousMatches,
                $scoreBreakdown,
                $lineageService
            ): TrendingTopic {
                $topic = TrendingTopic::query()->firstOrCreate(
                    [
                        'research_job_id' => $research->id,
                        'normalized_title' => $normalized,
                    ],
                    [
                        'brand_id'                 => $research->brand_id,
                        'title'                    => $title,
                        'cluster_id'               => $topicData['cluster_id'] ?? null,
                        'participating_platforms'  => $topicData['participating_platforms'] ?? null,
                        'is_cross_platform'        => (bool) ($topicData['is_cross_platform'] ?? false),
                        'cluster_confidence'       => isset($topicData['cluster_confidence']) ? (int) round($topicData['cluster_confidence'] * 100) : null,
                        'reconciliation_action'    => $topicData['reconciliation_action'] ?? null,
                        'reconciliation_rationale' => $topicData['reconciliation_rationale'] ?? null,
                        'merged_from_cluster_ids'  => $mergedFromIds !== [] ? $mergedFromIds : null,
                        'split_from_cluster_id'    => $splitFromId,
                        'ambiguous_matches'        => $ambiguousMatches,
                        'description'              => $topicData['description'] ?? null,
                        'summary'                  => $topicData['summary'] ?? null,
                        'content_angles'           => $topicData['content_angles'] ?? [],
                        'content_angle_status'     => $topicData['content_angle_status'] ?? 'unavailable',
                        'content_angle_error'      => $topicData['content_angle_error'] ?? null,
                        'category'                 => $topicData['category'] ?? 'general',
                        'relevance_score'          => $topicData['relevance_score'],
                        'relevance_reason'         => $topicData['relevance_reason'],
                        'momentum'                 => $topicData['momentum'] ?? null,
                        'momentum_evidence'        => $topicData['momentum_evidence'] ?? null,
                        'geographic_market'        => $topicData['geographic_market'] ?? null,
                        'opportunity_score'        => $topicData['opportunity_score'],
                        'score_breakdown'          => $scoreBreakdown,
                        'researched_at'            => now(),
                    ],
                );

                $lineageService->recordTopicLineage(
                    topic: $topic,
                    mergedFromClusterIds: $mergedFromIds,
                    splitFromClusterId: $splitFromId,
                    rationale: $topicData['reconciliation_rationale'] ?? null,
                );

                return $topic;
            });

            if (! empty($topicData['recommendation'])) {
                $recData = $topicData['recommendation'];
                $clusterId = $topicData['cluster_id'] ?? null;
                $mergedFromIds = array_values(array_filter($topicData['merged_from_cluster_ids'] ?? []));
                $candidateClusterIds = array_values(array_unique(array_filter([$clusterId, ...$mergedFromIds])));

                // Cross-run reconciliation: check if the brand already has a saved, used, or dismissed
                // recommendation for this cluster (including merged clusters) or normalized title.
                $priorRec = null;
                if (! empty($candidateClusterIds)) {
                    $priorRec = TrendRecommendation::query()
                        ->where('brand_id', $research->brand_id)
                        ->whereIn('cluster_id', $candidateClusterIds)
                        ->whereIn('status', ['saved', 'used', 'dismissed'])
                        ->latest('updated_at')
                        ->first();
                }
                if (! $priorRec) {
                    $priorRec = TrendRecommendation::query()
                        ->where('brand_id', $research->brand_id)
                        ->whereIn('status', ['saved', 'used', 'dismissed'])
                        ->whereHas('topic', fn ($q) => $q->where('brand_id', $research->brand_id)->where('normalized_title', $normalized))
                        ->latest('updated_at')
                        ->first();
                }

                TrendRecommendation::query()->updateOrCreate(
                    [
                        'brand_id' => $research->brand_id,
                        'trend_topic_id' => $topic->id,
                    ],
                    [
                        'cluster_id' => $clusterId,
                        'score' => $recData['score'] ?? $topic->relevance_score,
                        'relevance_classification' => $recData['relevance_classification'] ?? 'direct',
                        'explanation' => $recData['explanation'] ?? [],
                        'content_package' => $recData['content_package'] ?? [],
                        'target_platform' => $recData['target_platform'] ?? 'cross_platform',
                        'suggested_format' => $recData['suggested_format'] ?? 'short_video',
                        'status' => $priorRec?->status ?? 'generated',
                        'feedback_status' => $priorRec?->feedback_status,
                        'promoted_draft_id' => $priorRec?->promoted_draft_id,
                    ],
                );
            }

            foreach ($topicData['sources'] as $sourceData) {
                $source = TrendSource::query()->firstOrCreate(
                    ['source_key' => $sourceData['source_key']],
                    [
                        'name'              => $sourceData['source_name'],
                        'type'              => $sourceData['source_key'],
                        'connection_status' => 'ready',
                    ],
                );
                $source->update([
                    'last_successful_research_at' => now(),
                    'last_error'                  => null,
                ]);
                $persistedMetrics = Arr::only($sourceData['metrics'] ?? [], ['views', 'likes', 'comments', 'shares', 'score', 'interest']);
                if (! empty($sourceData['metric_units'])) {
                    $persistedMetrics['units'] = $sourceData['metric_units'];
                }
                if (! empty($sourceData['source_item_id'])) {
                    $persistedMetrics['source_item_id'] = $sourceData['source_item_id'];
                }
                if (! empty($sourceData['collected_at'])) {
                    $persistedMetrics['collected_at'] = $sourceData['collected_at'];
                }
                if (! empty($sourceData['provider_execution_id'])) {
                    $persistedMetrics['provider_execution_id'] = $sourceData['provider_execution_id'];
                }

                $normalizedUrl = $this->normalizeSourceUrl((string) $sourceData['url']);
                $urlHash = hash('sha256', $normalizedUrl);
                $itemId = ! empty($sourceData['source_item_id']) ? (string) $sourceData['source_item_id'] : null;

                // Deduplicate by (trend_topic_id, source_key, source_item_id) if item ID is present
                if ($itemId !== null) {
                    $existingByItem = TrendTopicSource::query()
                        ->where('trend_topic_id', $topic->id)
                        ->where('source_key', $sourceData['source_key'])
                        ->where('metrics->source_item_id', $itemId)
                        ->exists();
                    if ($existingByItem) {
                        continue;
                    }
                }

                TrendTopicSource::query()->firstOrCreate(
                    [
                        'trend_topic_id' => $topic->id,
                        'url_hash'       => $urlHash,
                    ],
                    [
                        'trend_source_id' => $source->id,
                        'source_key'      => $sourceData['source_key'],
                        'source_name'     => $sourceData['source_name'],
                        'title'           => $sourceData['title'],
                        'url'             => $sourceData['url'],
                        'published_at'    => $sourceData['published_at'] ?? null,
                        'summary'         => $sourceData['summary'] ?? null,
                        'evidence'        => $sourceData['evidence'] ?? null,
                        'metrics'         => $persistedMetrics,
                    ],
                );
            }
        }

        $hasFailures = collect($sourceStatuses)->contains(fn (array $source): bool => in_array(
            $source['status'],
            ['error', 'failed', 'timed_out', 'configuration_required', 'authorization_required', 'restricted', 'not_implemented', 'unsupported'],
            true,
        ));

        $providerSummary = $this->buildProviderSummary($research->filters['sources'] ?? [], $sourceStatuses);
        $discoveredTopicCount = $research->topics()->count();

        // ── Single atomic final update: status + result_state + result_meta ───
        // This is the ONE authoritative write for all completion fields.
        // result_state and result_meta must always be written here together
        // with status and completed_at to guarantee consistency.
        $research->update([
            'status'                 => $hasFailures ? 'partial' : 'completed',
            'completed_at'           => now(),
            'last_heartbeat_at'      => now(),
            'lease_expires_at'       => null,
            'source_status'          => $sourceStatuses,
            'result_state'           => $resultState,
            'result_meta'            => $resultMeta ?: null,
            'discovered_topic_count' => $discoveredTopicCount,
            'provider_summary'       => $providerSummary,
        ]);
    }

    /**
     * Build a structured provider execution summary for transparent reporting.
     *
     * @param  array<int, string>  $selectedSources
     * @param  array<int, array<string, mixed>>  $sourceStatuses
     * @return array<string, array<int, string>>
     */
    private function buildProviderSummary(array $selectedSources, array $sourceStatuses): array
    {
        $summary = [
            'selected' => array_values($selectedSources),
            'invoked' => [],
            'returned_results' => [],
            'zero_results' => [],
            'configuration_required' => [],
            'authorization_required' => [],
            'restricted' => [],
            'unsupported' => [],
            'timed_out' => [],
            'failed' => [],
        ];

        foreach ($sourceStatuses as $entry) {
            $key = (string) ($entry['source_key'] ?? '');
            $status = (string) ($entry['status'] ?? '');
            $count = (int) ($entry['result_count'] ?? 0);
            if ($key === '') {
                continue;
            }

            if ($status === 'configuration_required') {
                $summary['configuration_required'][] = $key;
                continue;
            }
            if ($status === 'authorization_required') {
                $summary['authorization_required'][] = $key;
                continue;
            }
            if ($status === 'restricted') {
                $summary['restricted'][] = $key;
                continue;
            }
            if (in_array($status, ['not_implemented', 'unsupported'], true)) {
                $summary['unsupported'][] = $key;
                continue;
            }

            $summary['invoked'][] = $key;
            if ($status === 'timed_out') {
                $summary['timed_out'][] = $key;
                $summary['failed'][] = $key;
            } elseif (in_array($status, ['error', 'failed'], true)) {
                $summary['failed'][] = $key;
            } elseif ($status === 'succeeded_empty' || $count === 0) {
                $summary['zero_results'][] = $key;
            } else {
                $summary['returned_results'][] = $key;
            }
        }

        return $summary;
    }

    public function failed(?Throwable $exception): void
    {
        $research = TrendResearchRecord::query()->find($this->researchJobId);
        if (! $research) {
            return;
        }

        $rawMessage = $exception?->getMessage() ?? 'Trend research failed.';
        $isTimeout = $exception instanceof ConnectionException
            || Str::contains(Str::lower($rawMessage), ['timed out', 'timeout', 'curl error 28']);
        $sanitizedMessage = $isTimeout
            ? 'Trend research timed out while waiting for the research engine.'
            : Str::limit(
                preg_replace(
                    ['/Bearer\s+[A-Za-z0-9._-]+/i', '/([?&](?:key|api_key|access_token)=)[^&\s]+/i'],
                    ['Bearer [REDACTED]', '$1[REDACTED]'],
                    $rawMessage
                ) ?? $rawMessage,
                500
            );

        $research->update([
            'status'            => 'failed',
            'result_state'      => $isTimeout ? 'timed_out' : ($research->result_state ?? 'all_sources_unavailable'),
            'error_message'     => $sanitizedMessage,
            'last_heartbeat_at' => now(),
            'lease_expires_at'  => null,
            'completed_at'      => now(),
        ]);
    }

    private function normalizeSourceUrl(string $url): string
    {
        return TrendUrlNormalizer::normalize($url);
    }
}
