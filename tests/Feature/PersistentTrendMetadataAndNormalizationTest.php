<?php

namespace Tests\Feature;

use App\Jobs\RunTrendResearch;
use App\Models\Brand;
use App\Models\TrendClusterLineage;
use App\Models\TrendingTopic;
use App\Models\TrendResearchJob;
use App\Models\User;
use App\Services\ClusterLineageService;
use App\Services\TrendUrlNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class PersistentTrendMetadataAndNormalizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_url_normalization_fixtures_match_python_contract(): void
    {
        $raw = file_get_contents(base_path('tests/Fixtures/url_normalization_fixtures.json'));
        $this->assertNotFalse($raw);

        $fixtures = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($fixtures);

        foreach ($fixtures as $case) {
            $this->assertSame(
                $case['expected'],
                TrendUrlNormalizer::normalize($case['input']),
                "Failed fixture: {$case['name']}"
            );
        }

        $this->assertSame('', TrendUrlNormalizer::normalize(null));
        $this->assertNotSame(
            TrendUrlNormalizer::normalize('https://example.com/article?id=101&utm_source=rss'),
            TrendUrlNormalizer::normalize('https://example.com/article?id=102&utm_source=rss')
        );
    }

    public function test_score_breakdown_persists_with_measured_and_heuristic_distinction_and_null_safety(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        $job1 = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'sb-1'),
            'filters' => ['sources' => ['youtube', 'reddit']],
        ]);

        $breakdown = [
            'final_score' => 84,
            'measured' => [
                'distinct_source_count' => 2,
                'platform_count' => 2,
                'evidence_count' => 3,
                'is_cross_platform' => true,
                'age_days' => null, // Missing published_at must stay null, never fabricated as 0
                'has_engagement_metrics' => true,
                'observed_metric_units' => [
                    'youtube' => ['views' => 'views'],
                    'reddit' => ['score' => 'upvotes'],
                ],
            ],
            'heuristic' => [
                'relevance_score' => 88,
                'relevance_weight' => 0.45,
                'timeliness_score' => 40,
                'timeliness_basis' => 'heuristic_default_missing_published_at',
                'timeliness_weight' => 0.25,
                'source_quality_score' => 65,
                'source_quality_weight' => 0.20,
                'geographic_score' => 50,
                'geographic_weight' => 0.10,
                'cross_platform_weight' => 1.15,
                'momentum_adjustment' => 2,
            ],
            'notes' => [
                'Platform-specific engagement metrics are never summed across incompatible units.',
            ],
        ];

        $payload = [
            'topics' => [
                [
                    'title' => 'Explainable AI Scoring Trend',
                    'category' => 'technology',
                    'relevance_score' => 88,
                    'relevance_reason' => 'Matches brand keywords.',
                    'opportunity_score' => 84,
                    'score_breakdown' => $breakdown,
                    'cluster_id' => 'cl_explainable_01',
                    'participating_platforms' => ['reddit', 'youtube'],
                    'is_cross_platform' => true,
                    'cluster_confidence' => 0.88,
                    'reconciliation_action' => 'created',
                    'sources' => [
                        [
                            'source_key' => 'youtube',
                            'source_name' => 'YouTube',
                            'title' => 'Explainable AI Scoring Trend',
                            'url' => 'https://www.youtube.com/watch?v=exp1&si=abc&feature=share',
                        ],
                    ],
                ],
            ],
            'sources' => [
                ['source_key' => 'youtube', 'source_name' => 'YouTube', 'status' => 'succeeded', 'result_count' => 1],
            ],
            'result_state' => 'success',
        ];

        Http::fake(['*/internal/v1/research' => Http::response($payload, 200)]);
        (new RunTrendResearch($job1->id))->handle();

        $topic = TrendingTopic::query()->where('research_job_id', $job1->id)->firstOrFail();
        $this->assertNotNull($topic->score_breakdown);
        $this->assertSame(84, $topic->score_breakdown['final_score']);
        $this->assertArrayHasKey('measured', $topic->score_breakdown);
        $this->assertArrayHasKey('heuristic', $topic->score_breakdown);
        $this->assertNull($topic->score_breakdown['measured']['age_days']);
        $this->assertSame(2, $topic->score_breakdown['measured']['distinct_source_count']);
        $this->assertSame(40, $topic->score_breakdown['heuristic']['timeliness_score']);

        // Old or un-scored record without score_breakdown remains null
        $legacyJob = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'completed',
            'criteria_hash' => hash('sha256', 'legacy'),
            'filters' => [],
        ]);
        $legacyTopic = TrendingTopic::query()->create([
            'brand_id' => $brand->id,
            'research_job_id' => $legacyJob->id,
            'title' => 'Legacy Topic Without Breakdown',
            'normalized_title' => 'legacy topic without breakdown',
            'relevance_score' => 60,
            'relevance_reason' => 'Legacy',
            'opportunity_score' => 55,
            'researched_at' => now()->subDays(5),
        ]);
        $this->assertNull($legacyTopic->fresh()->score_breakdown);

        // API returns score_breakdown for new topic and null for legacy topic
        $this->actingAs($user)
            ->getJson("/api/v1/brands/{$brand->id}/trends/{$topic->id}")
            ->assertOk()
            ->assertJsonPath('data.score_breakdown.final_score', 84)
            ->assertJsonPath('data.score_breakdown.measured.age_days', null);

        $this->actingAs($user)
            ->getJson("/api/v1/brands/{$brand->id}/trends/{$legacyTopic->id}")
            ->assertOk()
            ->assertJsonPath('data.score_breakdown', null);
    }

    public function test_invalid_score_breakdown_structure_is_rejected(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'invalid-sb'),
            'filters' => ['sources' => ['rss']],
        ]);

        Http::fake([
            '*/internal/v1/research' => Http::response([
                'topics' => [
                    [
                        'title' => 'Bad Breakdown',
                        'relevance_score' => 70,
                        'relevance_reason' => 'Match',
                        'opportunity_score' => 70,
                        'score_breakdown' => ['final_score' => 999], // missing measured/heuristic + out of range
                        'sources' => [
                            ['source_key' => 'rss', 'source_name' => 'RSS', 'title' => 'Bad Breakdown', 'url' => 'https://example.com/1'],
                        ],
                    ],
                ],
                'sources' => [['source_key' => 'rss', 'source_name' => 'RSS', 'status' => 'succeeded', 'result_count' => 1]],
            ], 200),
        ]);

        $this->expectException(ValidationException::class);
        (new RunTrendResearch($job->id))->handle();
    }

    public function test_merge_and_split_lineage_persist_idempotently_and_reject_self_or_circular_refs(): void
    {
        $userA = User::factory()->create();
        $brandA = Brand::factory()->for($userA)->create();
        $userB = User::factory()->create();
        $brandB = Brand::factory()->for($userB)->create();

        $jobA1 = TrendResearchJob::query()->create([
            'user_id' => $userA->id,
            'brand_id' => $brandA->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'merge-1'),
            'filters' => ['sources' => ['rss']],
        ]);

        $mergePayload = [
            'topics' => [
                [
                    'title' => 'Unified AI Policy Cluster',
                    'relevance_score' => 82,
                    'relevance_reason' => 'Direct match',
                    'opportunity_score' => 79,
                    'cluster_id' => 'cl_primary_alpha',
                    'reconciliation_action' => 'merged',
                    'reconciliation_rationale' => 'Merged cl_legacy_beta into cl_primary_alpha.',
                    'merged_from_cluster_ids' => ['cl_legacy_beta'],
                    'ambiguous_matches' => [
                        ['candidate_cluster_id' => 'cl_borderline_gamma', 'similarity' => 0.48, 'reason' => 'borderline'],
                    ],
                    'sources' => [
                        ['source_key' => 'rss', 'source_name' => 'RSS', 'title' => 'Unified AI Policy', 'url' => 'https://example.com/policy'],
                    ],
                ],
                [
                    'title' => 'Split AI Policy Subtopic',
                    'relevance_score' => 74,
                    'relevance_reason' => 'Direct match',
                    'opportunity_score' => 70,
                    'cluster_id' => 'cl_split_delta',
                    'reconciliation_action' => 'split',
                    'reconciliation_rationale' => 'Split from cl_primary_alpha.',
                    'split_from_cluster_id' => 'cl_primary_alpha',
                    'sources' => [
                        ['source_key' => 'rss', 'source_name' => 'RSS', 'title' => 'Split AI Policy', 'url' => 'https://example.com/split'],
                    ],
                ],
            ],
            'sources' => [['source_key' => 'rss', 'source_name' => 'RSS', 'status' => 'succeeded', 'result_count' => 2]],
        ];

        Http::fake(['*/internal/v1/research' => Http::response($mergePayload, 200)]);
        (new RunTrendResearch($jobA1->id))->handle();

        $mergedTopic = TrendingTopic::query()
            ->where('research_job_id', $jobA1->id)
            ->where('cluster_id', 'cl_primary_alpha')
            ->firstOrFail();
        $this->assertSame(['cl_legacy_beta'], $mergedTopic->merged_from_cluster_ids);
        $this->assertSame('merged', $mergedTopic->reconciliation_action);
        $this->assertCount(1, $mergedTopic->ambiguous_matches);

        $splitTopic = TrendingTopic::query()
            ->where('research_job_id', $jobA1->id)
            ->where('cluster_id', 'cl_split_delta')
            ->firstOrFail();
        $this->assertSame('cl_primary_alpha', $splitTopic->split_from_cluster_id);
        $this->assertSame('split', $splitTopic->reconciliation_action);

        // Internal ambiguous_matches must NOT be leaked in API payload
        $apiResponse = $this->actingAs($userA)->getJson("/api/v1/brands/{$brandA->id}/trends/{$mergedTopic->id}");
        $apiResponse->assertOk();
        $this->assertArrayNotHasKey('ambiguous_matches', $apiResponse->json('data'));

        // Repeated persistence on a second job does NOT duplicate lineage history
        $jobA2 = TrendResearchJob::query()->create([
            'user_id' => $userA->id,
            'brand_id' => $brandA->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'merge-2'),
            'filters' => ['sources' => ['rss']],
        ]);
        Http::fake(['*/internal/v1/research' => Http::response($mergePayload, 200)]);
        (new RunTrendResearch($jobA2->id))->handle();

        $this->assertSame(
            2,
            TrendClusterLineage::query()->where('brand_id', $brandA->id)->count()
        );

        // Brand B has zero lineage rows (brand isolation)
        $this->assertSame(
            0,
            TrendClusterLineage::query()->where('brand_id', $brandB->id)->count()
        );

        // Self-reference is rejected
        $lineageService = app(ClusterLineageService::class);
        try {
            $lineageService->recordEdge($brandA->id, 'cl_primary_alpha', 'cl_primary_alpha', 'merge');
            $this->fail('Expected self-referential lineage to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Self-referential', $e->getMessage());
        }

        // Circular lineage (cl_split_delta -> cl_legacy_beta, where cl_legacy_beta -> cl_primary_alpha -> cl_split_delta exists) is rejected
        try {
            $lineageService->recordEdge($brandA->id, 'cl_legacy_beta', 'cl_split_delta', 'merge');
            $this->fail('Expected circular lineage to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Circular', $e->getMessage());
        }

        // Brand B CAN record cl_split_delta -> cl_legacy_beta because lineage is brand-isolated
        $brandBEdge = $lineageService->recordEdge($brandB->id, 'cl_legacy_beta', 'cl_split_delta', 'merge');
        $this->assertSame($brandB->id, $brandBEdge->brand_id);
    }
}
