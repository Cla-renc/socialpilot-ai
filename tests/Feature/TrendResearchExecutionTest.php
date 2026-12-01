<?php

namespace Tests\Feature;

use App\Jobs\RunTrendResearch;
use App\Models\Brand;
use App\Models\TrendingTopic;
use App\Models\TrendRecommendation;
use App\Models\TrendResearchJob;
use App\Models\User;
use App\Services\TrendResearchProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TrendResearchExecutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.trends.engine_url', 'http://trend-engine:8080');
        Config::set('services.trends.internal_token', 'test-internal-token');
        Config::set('services.ops.cron_secret', 'test-ops-secret-12345');
    }

    private function fakeSuccessEngine(array $overrides = []): void
    {
        $payload = array_merge([
            'topics' => [[
                'title' => 'Sustainable Packaging Innovations',
                'description' => 'Growing interest in biodegradable packaging.',
                'summary' => 'Verified across Google Trends and RSS.',
                'content_angles' => ['Zero-waste unboxing'],
                'content_angle_status' => 'completed',
                'category' => 'educational',
                'relevance_score' => 86,
                'relevance_reason' => 'Matches brand sustainability focus.',
                'momentum' => null,
                'geographic_market' => 'US',
                'opportunity_score' => 80,
                'cluster_id' => 'cl_packaging_01',
                'participating_platforms' => ['google_trends', 'rss'],
                'is_cross_platform' => true,
                'cluster_confidence' => 0.90,
                'recommendation' => [
                    'score' => 86,
                    'relevance_classification' => 'direct',
                    'explanation' => ['why_it_matters' => 'Core audience priority.'],
                    'content_package' => [
                        'recommended_angle' => 'Why packaging matters',
                        'alternative_hooks' => ['Hook A', 'Hook B', 'Hook C'],
                        'draft_caption' => 'Sample draft caption.',
                    ],
                    'target_platform' => 'cross_platform',
                    'suggested_format' => 'carousel',
                ],
                'sources' => [[
                    'source_key' => 'google_trends',
                    'source_name' => 'Google Trends (US)',
                    'title' => 'Sustainable Packaging Search Surge',
                    'url' => 'https://trends.google.com/trends/explore?q=sustainable+packaging',
                    'published_at' => now()->toIso8601String(),
                    'evidence' => 'Search volume: 20,000+',
                    'metrics' => ['interest' => 20000],
                ]],
            ]],
            'sources' => [
                ['source_key' => 'google_trends', 'source_name' => 'Google Trends', 'status' => 'success', 'result_count' => 1],
                ['source_key' => 'rss', 'source_name' => 'Configured RSS feeds', 'status' => 'success', 'result_count' => 0],
            ],
            'result_state' => 'success',
        ], $overrides);

        Http::fake([
            'http://trend-engine:8080/internal/v1/research' => Http::response($payload, 200),
        ]);
    }

    public function test_bounded_processor_consumes_queued_job_and_persists_provider_summary(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        Queue::fake();
        $this->actingAs($user)->post(route('brands.trends.research', $brand), [
            'days' => 30,
            'sources' => ['google_trends', 'rss'],
        ])->assertRedirect();

        $job = TrendResearchJob::query()->where('brand_id', $brand->id)->firstOrFail();
        $this->assertSame('queued', $job->status);

        $summary = app(TrendResearchProcessor::class)->processPending(maxJobs: 3, maxSeconds: 20);

        $this->assertSame(1, $summary['processed']);
        $this->assertSame(1, $summary['completed']);

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertSame(1, $job->attempts);
        $this->assertSame(1, $job->discovered_topic_count);
        $this->assertNotNull($job->started_at);
        $this->assertNotNull($job->last_heartbeat_at);
        $this->assertNull($job->lease_expires_at);
        $this->assertNotNull($job->completed_at);
        $this->assertSame(['google_trends', 'rss'], $job->provider_summary['selected']);
        $this->assertSame(['google_trends'], $job->provider_summary['returned_results']);
        $this->assertSame(['rss'], $job->provider_summary['zero_results']);
    }

    public function test_concurrent_claims_cannot_execute_same_job_twice(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'concurrent-test'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $processor = app(TrendResearchProcessor::class);
        $firstClaim = $processor->claimSpecificJob($job->id);
        $secondClaim = $processor->claimSpecificJob($job->id);

        $this->assertNotNull($firstClaim);
        $this->assertNull($secondClaim);

        $processor->executeClaimed($firstClaim);
        // Subsequent queue worker invocation must be a no-op
        (new RunTrendResearch($job->id))->handle();

        Http::assertSentCount(1);
        $this->assertSame('completed', $job->fresh()->status);
    }

    public function test_stale_running_jobs_are_recovered_and_timed_out_after_max_attempts(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        $recoverable = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'running',
            'attempts' => 1,
            'criteria_hash' => hash('sha256', 'stale-1'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
            'started_at' => now()->subMinutes(10),
            'lease_expires_at' => now()->subMinutes(5),
        ]);

        $exhausted = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'running',
            'attempts' => 3,
            'criteria_hash' => hash('sha256', 'stale-2'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
            'started_at' => now()->subMinutes(10),
            'lease_expires_at' => now()->subMinutes(5),
        ]);

        $recovery = app(TrendResearchProcessor::class)->recoverStaleJobs();

        $this->assertSame(1, $recovery['requeued']);
        $this->assertSame(1, $recovery['failed']);

        $this->assertSame('queued', $recoverable->fresh()->status);
        $this->assertNull($recoverable->fresh()->lease_expires_at);

        $this->assertSame('failed', $exhausted->fresh()->status);
        $this->assertSame('timed_out', $exhausted->fresh()->result_state);
        $this->assertNotNull($exhausted->fresh()->completed_at);
    }

    public function test_timeout_exception_records_timed_out_state_and_sanitized_error(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out with Bearer secret-token-xyz');
        });

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'timeout-test'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $updated = app(TrendResearchProcessor::class)->processJob($job);

        $this->assertSame('failed', $updated->status);
        $this->assertSame('timed_out', $updated->result_state);
        $this->assertStringNotContainsString('secret-token-xyz', (string) $updated->error_message);
    }

    public function test_dashboard_metrics_exclude_queued_jobs_from_running_and_polling_reflects_progress(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'polling-test'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $this->actingAs($user)
            ->getJson(route('brands.trends.status', $brand))
            ->assertOk()
            ->assertJsonPath('metrics.running', 0)
            ->assertJsonPath('metrics.queued', 1)
            ->assertJsonPath('job.status', 'queued')
            ->assertJsonPath('job.status_label', 'Waiting to be processed');

        $this->actingAs($user)
            ->postJson(route('brands.trends.run', [$brand, $job]))
            ->assertOk()
            ->assertJsonPath('job.status', 'completed')
            ->assertJsonPath('job.status_label', 'Completed successfully');

        $this->actingAs($user)
            ->getJson(route('brands.trends.status', $brand))
            ->assertOk()
            ->assertJsonPath('metrics.running', 0)
            ->assertJsonPath('metrics.queued', 0)
            ->assertJsonPath('job.status', 'completed')
            ->assertJsonPath('job.discovered_topic_count', 1);
    }

    public function test_internal_ops_cycle_executes_bounded_trend_research_and_enforces_auth(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'ops-cycle-test'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $this->postJson('/api/internal/ops/cycle')->assertStatus(401);

        $response = $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('trend_research.processed', 1)
            ->assertJsonPath('trend_research.completed', 1);

        $this->assertSame('completed', $job->fresh()->status);
    }

    public function test_reexecution_preserves_existing_topics_and_user_saved_recommendations(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        $priorJob = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'completed',
            'criteria_hash' => hash('sha256', 'prior-rec-job'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);
        $priorTopic = TrendingTopic::query()->create([
            'brand_id' => $brand->id,
            'research_job_id' => $priorJob->id,
            'title' => 'Sustainable Packaging Innovations',
            'normalized_title' => 'sustainable packaging innovations',
            'cluster_id' => 'cl_packaging_01',
            'category' => 'educational',
            'relevance_score' => 86,
            'relevance_reason' => 'Matches brand.',
            'opportunity_score' => 80,
            'researched_at' => now()->subDay(),
        ]);
        TrendRecommendation::query()->create([
            'brand_id' => $brand->id,
            'trend_topic_id' => $priorTopic->id,
            'cluster_id' => 'cl_packaging_01',
            'score' => 86,
            'relevance_classification' => 'direct',
            'explanation' => ['why_it_matters' => 'Saved earlier'],
            'content_package' => ['recommended_angle' => 'Angle'],
            'target_platform' => 'cross_platform',
            'suggested_format' => 'carousel',
            'status' => 'saved',
        ]);

        $newJob = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'new-rec-job'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        app(TrendResearchProcessor::class)->processJob($newJob);

        $newTopic = TrendingTopic::query()->where('research_job_id', $newJob->id)->firstOrFail();
        $this->assertDatabaseHas('trend_recommendations', [
            'brand_id' => $brand->id,
            'trend_topic_id' => $newTopic->id,
            'status' => 'saved',
        ]);
    }
}
