<?php

namespace Tests\Feature;

use App\Jobs\RunTrendResearch;
use App\Models\Brand;
use App\Models\TrendingTopic;
use App\Models\TrendRecommendation;
use App\Models\TrendResearchJob;
use App\Models\TrendTopicSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnifiedClusteringAndReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_deduplicates_sources_by_item_id_and_normalized_url_while_preserving_metrics(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        $jobRecord = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'dedup-item-id'),
            'filters' => ['sources' => ['youtube', 'reddit']],
        ]);

        $publishedAt = now()->subHours(5)->toIso8601String();
        $collectedAt = now()->toIso8601String();

        $mockPayload = [
            'topics' => [
                [
                    'title' => 'AI Agent Workflows 2026',
                    'description' => 'Cross-platform AI workflow trend.',
                    'summary' => 'Cross-platform AI workflow trend.',
                    'category' => 'technology',
                    'relevance_score' => 86,
                    'relevance_reason' => 'Direct keyword match.',
                    'momentum' => null,
                    'momentum_evidence' => 'Insufficient historical evidence.',
                    'lifecycle_status' => 'insufficient_history',
                    'opportunity_score' => 80,
                    'cluster_id' => 'cl_ai_agent_workflows',
                    'participating_platforms' => ['reddit', 'youtube'],
                    'is_cross_platform' => true,
                    'cluster_confidence' => 0.90,
                    'sources' => [
                        [
                            'source_key' => 'youtube',
                            'source_name' => 'YouTube Data API',
                            'source_item_id' => 'yt_video_99',
                            'title' => 'AI Agent Workflows 2026',
                            'url' => 'https://www.youtube.com/watch?v=99&utm_source=feed',
                            'published_at' => $publishedAt,
                            'collected_at' => $collectedAt,
                            'provider_execution_id' => 'research-'.$jobRecord->id.':youtube',
                            'metrics' => ['views' => 15000],
                            'metric_units' => ['views' => 'views'],
                        ],
                        [
                            'source_key' => 'youtube',
                            'source_item_id' => 'yt_video_99',
                            'source_name' => 'YouTube Data API',
                            'title' => 'AI Agent Workflows 2026 (Duplicate)',
                            'url' => 'https://youtube.com/watch?v=99',
                            'published_at' => $publishedAt,
                            'collected_at' => $collectedAt,
                            'metrics' => ['views' => 15000],
                        ],
                        [
                            'source_key' => 'reddit',
                            'source_name' => 'Reddit',
                            'title' => 'AI Agent Workflows Discussion',
                            'url' => 'https://reddit.com/r/ai/comments/abc',
                            'published_at' => $publishedAt,
                            'collected_at' => $collectedAt,
                            'metrics' => ['score' => 320, 'comments' => 45],
                            'metric_units' => ['score' => 'upvotes', 'comments' => 'comments'],
                        ],
                    ],
                ],
            ],
            'sources' => [
                ['source_key' => 'youtube', 'source_name' => 'YouTube Data API', 'status' => 'succeeded', 'result_count' => 2],
                ['source_key' => 'reddit', 'source_name' => 'Reddit', 'status' => 'succeeded', 'result_count' => 1],
            ],
            'result_state' => 'success',
        ];

        Http::fake(['*/internal/v1/research' => Http::response($mockPayload, 200)]);

        (new RunTrendResearch($jobRecord->id))->handle();

        $topic = TrendingTopic::query()->where('research_job_id', $jobRecord->id)->firstOrFail();
        // Only 2 distinct sources persisted (duplicate yt_video_99 skipped)
        $this->assertEquals(2, TrendTopicSource::query()->where('trend_topic_id', $topic->id)->count());

        $redditSource = TrendTopicSource::query()
            ->where('trend_topic_id', $topic->id)
            ->where('source_key', 'reddit')
            ->firstOrFail();
        // Reddit score & units preserved, missing views not fabricated
        $this->assertEquals(320, $redditSource->metrics['score']);
        $this->assertArrayNotHasKey('views', $redditSource->metrics);
        $this->assertEquals(['score' => 'upvotes', 'comments' => 'comments'], $redditSource->metrics['units']);

        // API response exposes lifecycle_status = insufficient_history for null momentum
        $apiResponse = $this->actingAs($user)->getJson("/api/v1/brands/{$brand->id}/trends");
        $apiResponse->assertOk()
            ->assertJsonPath('data.0.lifecycle_status', 'insufficient_history')
            ->assertJsonPath('data.0.cluster_id', 'cl_ai_agent_workflows')
            ->assertJsonPath('data.0.source_count', 2);
    }

    public function test_reconciliation_preserves_dismissed_and_merged_recommendation_state_and_isolates_tenants(): void
    {
        $userA = User::factory()->create();
        $brandA = Brand::factory()->for($userA)->create();

        $userB = User::factory()->create();
        $brandB = Brand::factory()->for($userB)->create();

        // Brand A has an existing dismissed recommendation on cl_old_alpha
        $jobA1 = TrendResearchJob::query()->create([
            'user_id' => $userA->id,
            'brand_id' => $brandA->id,
            'status' => 'completed',
            'criteria_hash' => hash('sha256', 'a1'),
            'filters' => [],
        ]);
        $topicA1 = TrendingTopic::query()->create([
            'brand_id' => $brandA->id,
            'research_job_id' => $jobA1->id,
            'cluster_id' => 'cl_old_alpha',
            'title' => 'Legacy Alpha Story',
            'normalized_title' => 'legacy alpha story',
            'relevance_score' => 70,
            'relevance_reason' => 'Match',
            'opportunity_score' => 70,
            'researched_at' => now()->subDays(2),
        ]);
        TrendRecommendation::query()->create([
            'brand_id' => $brandA->id,
            'trend_topic_id' => $topicA1->id,
            'cluster_id' => 'cl_old_alpha',
            'score' => 70,
            'relevance_classification' => 'adjacent',
            'explanation' => ['why_it_matters' => 'Relevant'],
            'content_package' => ['recommended_angle' => 'Angle'],
            'status' => 'dismissed',
            'feedback_status' => 'not_relevant',
        ]);

        // Brand B has a saved recommendation with the SAME cluster_id cl_merged_beta (must NOT leak to Brand A!)
        $jobB1 = TrendResearchJob::query()->create([
            'user_id' => $userB->id,
            'brand_id' => $brandB->id,
            'status' => 'completed',
            'criteria_hash' => hash('sha256', 'b1'),
            'filters' => [],
        ]);
        $topicB1 = TrendingTopic::query()->create([
            'brand_id' => $brandB->id,
            'research_job_id' => $jobB1->id,
            'cluster_id' => 'cl_merged_beta',
            'title' => 'Private Tenant B Story',
            'normalized_title' => 'private tenant b story',
            'relevance_score' => 95,
            'relevance_reason' => 'Private',
            'opportunity_score' => 95,
            'researched_at' => now()->subDays(1),
        ]);
        TrendRecommendation::query()->create([
            'brand_id' => $brandB->id,
            'trend_topic_id' => $topicB1->id,
            'cluster_id' => 'cl_merged_beta',
            'score' => 95,
            'relevance_classification' => 'direct',
            'explanation' => ['why_it_matters' => 'Private B'],
            'content_package' => ['recommended_angle' => 'Private B Angle'],
            'status' => 'saved',
        ]);

        // Brand A runs research again; Python merges cl_old_alpha into cl_merged_beta
        $jobA2 = TrendResearchJob::query()->create([
            'user_id' => $userA->id,
            'brand_id' => $brandA->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'a2'),
            'filters' => ['sources' => ['rss']],
        ]);

        $capturedPayload = null;
        Http::fake([
            '*/internal/v1/research' => function ($request) use (&$capturedPayload) {
                $capturedPayload = $request->data();

                return Http::response([
                    'topics' => [
                        [
                            'title' => 'Unified Alpha Story',
                            'description' => 'Updated headline.',
                            'summary' => 'Updated headline.',
                            'category' => 'general',
                            'relevance_score' => 75,
                            'relevance_reason' => 'Match',
                            'opportunity_score' => 76,
                            'cluster_id' => 'cl_merged_beta',
                            'merged_from_cluster_ids' => ['cl_old_alpha'],
                            'reconciliation_action' => 'merged',
                            'participating_platforms' => ['rss'],
                            'is_cross_platform' => false,
                            'recommendation' => [
                                'score' => 75,
                                'relevance_classification' => 'direct',
                                'explanation' => ['why_it_matters' => 'Updated'],
                                'content_package' => ['recommended_angle' => 'Updated Angle'],
                            ],
                            'sources' => [
                                [
                                    'source_key' => 'rss',
                                    'source_name' => 'RSS',
                                    'title' => 'Unified Alpha Story',
                                    'url' => 'https://news.example/alpha',
                                ],
                            ],
                        ],
                    ],
                    'sources' => [
                        ['source_key' => 'rss', 'source_name' => 'RSS', 'status' => 'succeeded', 'result_count' => 1],
                    ],
                    'result_state' => 'success',
                ], 200);
            },
        ]);

        (new RunTrendResearch($jobA2->id))->handle();

        // Verify Brand B's historical topic was NEVER sent to Python for Brand A's job
        $sentTitles = collect($capturedPayload['brand']['historical_topics'] ?? [])->pluck('title')->all();
        $this->assertContains('Legacy Alpha Story', $sentTitles);
        $this->assertNotContains('Private Tenant B Story', $sentTitles);

        // Verify Brand A's new recommendation inherits Brand A's 'dismissed' status (NOT Brand B's 'saved'!)
        $newTopicA2 = TrendingTopic::query()->where('research_job_id', $jobA2->id)->firstOrFail();
        $this->assertDatabaseHas('trend_recommendations', [
            'brand_id' => $brandA->id,
            'trend_topic_id' => $newTopicA2->id,
            'cluster_id' => 'cl_merged_beta',
            'status' => 'dismissed',
            'feedback_status' => 'not_relevant',
        ]);
    }
}
