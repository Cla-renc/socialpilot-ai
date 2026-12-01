<?php

namespace Tests\Feature;

use App\Jobs\RunTrendResearch;
use App\Models\Brand;
use App\Models\TrendingTopic;
use App\Models\TrendRecommendation;
use App\Models\TrendResearchJob;
use App\Models\User;
use App\Services\MonotonicClock;
use App\Services\TrendResearchProcessor;
use App\Services\TrendResearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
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

    public function test_internal_ops_cycle_processes_at_most_one_job_and_passes_bounded_budgets(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        $first = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'cycle-cap-1'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);
        $second = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'cycle-cap-2'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $response = $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ]);

        $response->assertOk()
            ->assertJsonPath('trend_research.processed', 1)
            ->assertJsonPath('trend_research.completed', 1);

        $this->assertSame('completed', $first->fresh()->status);
        $this->assertSame('queued', $second->fresh()->status);
    }

    public function test_internal_ops_cycle_enforces_18s_research_budget_and_15s_queue_max_time(): void
    {
        $processor = Mockery::mock(TrendResearchProcessor::class);
        $processor->shouldReceive('processPending')
            ->once()
            ->with(1, 18)
            ->andReturn([
                'processed' => 0,
                'completed' => 0,
                'partial' => 0,
                'failed' => 0,
                'stale_recovered' => 0,
                'stale_failed' => 0,
                'duration_seconds' => 0.01,
                'jobs' => [],
            ]);
        $this->app->instance(TrendResearchProcessor::class, $processor);

        Artisan::shouldReceive('call')
            ->once()
            ->with('trends:schedule', [], Mockery::any())
            ->andReturn(0);
        Artisan::shouldReceive('call')
            ->once()
            ->with('queue:work', [
                '--queue' => 'default',
                '--stop-when-empty' => true,
                '--max-jobs' => 10,
                '--max-time' => 15,
                '--tries' => 3,
            ], Mockery::any())
            ->andReturn(0);

        $this->postJson('/api/internal/ops/cycle', [], [
            'X-Ops-Secret' => 'test-ops-secret-12345',
        ])->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_internal_ops_cycle_rejects_invalid_or_unconfigured_secret_and_enforces_rate_limit(): void
    {
        Config::set('services.ops.cron_secret', '');
        $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ])->assertStatus(503);

        Config::set('services.ops.cron_secret', 'test-ops-secret-12345');

        // 1 request above (503) + 9 invalid requests below = 10 requests in 1 minute
        for ($i = 0; $i < 9; $i++) {
            $this->postJson('/api/internal/ops/cycle', [], [
                'Authorization' => 'Bearer wrong-secret',
            ])->assertStatus(401);
        }

        // 11th request within 1 minute is rate-limited
        $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ])->assertStatus(429);
    }

    public function test_internal_ops_cycle_returns_429_when_cycle_lock_is_held(): void
    {
        $lock = Cache::lock('internal_ops_cycle_lock', 60);
        $this->assertTrue($lock->get());

        try {
            $this->postJson('/api/internal/ops/cycle', [], [
                'Authorization' => 'Bearer test-ops-secret-12345',
            ])->assertStatus(429)
                ->assertJsonPath('status', 'locked');
        } finally {
            $lock->release();
        }
    }

    public function test_internal_ops_cycle_sanitizes_errors_and_releases_lock_on_failure(): void
    {
        Log::spy();

        $processor = Mockery::mock(TrendResearchProcessor::class);
        $processor->shouldReceive('processPending')
            ->once()
            ->andThrow(new RuntimeException('SQLSTATE[HY000] failed calling https://api.test?api_key=SECRET_KEY_123 with Bearer SECRET_TOK_999'));
        $this->app->instance(TrendResearchProcessor::class, $processor);

        $response = $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ]);

        $response->assertStatus(500)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Operational cycle failed due to an internal error.');

        $body = $response->getContent() ?: '';
        $this->assertStringNotContainsString('SECRET_KEY_123', $body);
        $this->assertStringNotContainsString('SECRET_TOK_999', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);

        Log::shouldHaveReceived('error')
            ->withArgs(function (string $msg, array $context): bool {
                $logged = $context['message'] ?? '';

                return $msg === 'Internal ops cycle encountered an error'
                    && str_contains($logged, 'api_key=[REDACTED]')
                    && str_contains($logged, 'Bearer [REDACTED]')
                    && ! str_contains($logged, 'SECRET_KEY_123')
                    && ! str_contains($logged, 'SECRET_TOK_999');
            })
            ->atLeast()
            ->once();

        $reacquired = Cache::lock('internal_ops_cycle_lock', 60);
        $this->assertTrue($reacquired->get());
        $reacquired->release();
    }

    public function test_dashboard_and_scheduler_share_processor_without_duplicate_execution(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'shared-processor-job'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        // Dashboard claims and completes the job first
        $this->actingAs($user)
            ->postJson(route('brands.trends.run', [$brand, $job]))
            ->assertOk()
            ->assertJsonPath('job.status', 'completed')
            ->assertJsonPath('job.attempts', 1);

        // Scheduler cycle runs afterwards and must not re-claim or re-execute the job
        $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ])->assertOk()
            ->assertJsonPath('trend_research.processed', 0);

        $this->assertSame(1, (int) $job->fresh()->attempts);
        $this->assertSame(1, TrendingTopic::query()->where('research_job_id', $job->id)->count());
    }

    public function test_process_pending_stops_claiming_when_insufficient_budget_remains(): void
    {
        $this->fakeSuccessEngine();

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'insufficient-budget'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        // maxSeconds=4 is below the 5-second minimum claim threshold
        $summary = app(TrendResearchProcessor::class)->processPending(maxJobs: 1, maxSeconds: 4);

        $this->assertSame(0, $summary['processed']);
        $this->assertSame('queued', $job->fresh()->status);
    }

    public function test_internal_ops_cycle_bounds_provider_timeout_and_marks_timed_out_job_failed(): void
    {
        $clock = new class extends MonotonicClock {
            public float $now = 1000.0;
            public function nowSeconds(): float
            {
                return $this->now;
            }
        };
        $this->app->instance(MonotonicClock::class, $clock);

        // Advance clock by 30s during trends:schedule -> remaining researchBudget = 42 - 30 - 2 = 10s
        Artisan::shouldReceive('call')
            ->once()
            ->with('trends:schedule', [], Mockery::any())
            ->andReturnUsing(function () use ($clock) {
                $clock->now += 30.0;
                return 0;
            });
        Artisan::shouldReceive('call')
            ->zeroOrMoreTimes()
            ->with('queue:work', Mockery::any(), Mockery::any())
            ->andReturn(0);

        $capturedTimeout = null;
        Http::fake([
            'http://trend-engine:8080/internal/v1/research' => function ($request, array $options = []) use (&$capturedTimeout) {
                $capturedTimeout = $options['timeout'] ?? null;
                throw new ConnectionException('cURL error 28: Operation timed out after 10000 milliseconds with Bearer secret-abc');
            },
        ]);

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'timeout-bounded'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $response = $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('trend_research.processed', 1)
            ->assertJsonPath('trend_research.failed', 1)
            ->assertJsonPath('trend_research.completed', 0);

        $this->assertNotNull($capturedTimeout);
        $this->assertLessThanOrEqual(10, $capturedTimeout);
        $this->assertGreaterThanOrEqual(5, $capturedTimeout);

        $fresh = $job->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertSame('timed_out', $fresh->result_state);
        $this->assertNull($fresh->lease_expires_at);
        $this->assertStringNotContainsString('secret-abc', (string) $fresh->error_message);
    }

    public function test_internal_ops_cycle_skips_research_and_queue_work_when_monotonic_budget_is_exhausted(): void
    {
        $clock = new class extends MonotonicClock {
            public float $now = 2000.0;
            public function nowSeconds(): float
            {
                return $this->now;
            }
        };
        $this->app->instance(MonotonicClock::class, $clock);

        $processor = Mockery::mock(TrendResearchProcessor::class);
        $processor->shouldNotReceive('processPending');
        $this->app->instance(TrendResearchProcessor::class, $processor);

        Artisan::shouldReceive('call')
            ->once()
            ->with('trends:schedule', [], Mockery::any())
            ->andReturnUsing(function () use ($clock) {
                // Consume 41s of the 42s cycle budget
                $clock->now += 41.0;
                return 0;
            });

        Artisan::shouldNotReceive('call')->with('queue:work', Mockery::any(), Mockery::any());

        $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('trend_research.processed', 0);
    }

    public function test_queue_work_cannot_bypass_max_jobs_cap_for_second_queued_research_job(): void
    {
        $this->fakeSuccessEngine();
        Config::set('queue.default', 'database');

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        // Dispatch two async jobs via TrendResearchService (pushes to trend-research queue)
        [$job1] = app(TrendResearchService::class)->start($brand, $user, [
            'days' => 30,
            'sources' => ['google_trends'],
        ]);
        [$job2] = app(TrendResearchService::class)->start($brand, $user, [
            'days' => 14,
            'sources' => ['google_trends'],
        ]);

        $response = $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ]);

        $response->assertOk()
            ->assertJsonPath('trend_research.processed', 1);

        $this->assertSame('completed', $job1->fresh()->status);
        $this->assertSame('queued', $job2->fresh()->status);
    }

    public function test_scheduled_command_failure_returns_sanitized_500_and_releases_cycle_lock(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('trends:schedule', [], Mockery::any())
            ->andThrow(new RuntimeException('Schedule failed with Bearer TOP_SECRET_TOKEN'));

        $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ])->assertStatus(500)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Operational cycle failed due to an internal error.');

        $reacquired = Cache::lock('internal_ops_cycle_lock', 60);
        $this->assertTrue($reacquired->get());
        $reacquired->release();
    }

    public function test_async_research_creation_persists_record_without_stranding_laravel_jobs_or_deleting_existing(): void
    {
        Config::set('queue.default', 'database');

        // Pre-existing unrelated queued job must not be touched or deleted
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendUpcomingPostReminderJob']),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ]);

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        [$record, $created] = app(TrendResearchService::class)->start($brand, $user, [
            'days' => 30,
            'sources' => ['google_trends'],
        ]);

        $this->assertTrue($created);
        $this->assertSame('queued', $record->status);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'trend-research')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());
    }

    public function test_internal_ops_cycle_invokes_trends_schedule_and_never_unrestricted_schedule_run(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('trends:schedule', [], Mockery::any())
            ->andReturn(0);
        Artisan::shouldReceive('call')
            ->once()
            ->with('queue:work', [
                '--queue' => 'default',
                '--stop-when-empty' => true,
                '--max-jobs' => 10,
                '--max-time' => 15,
                '--tries' => 3,
            ], Mockery::any())
            ->andReturn(0);

        Artisan::shouldNotReceive('call')->with('schedule:run', Mockery::any(), Mockery::any());
        Artisan::shouldNotReceive('call')->with('db:backup', Mockery::any(), Mockery::any());
        Artisan::shouldNotReceive('call')->with('analytics:collect', Mockery::any(), Mockery::any());

        $this->postJson('/api/internal/ops/cycle', [], [
            'Authorization' => 'Bearer test-ops-secret-12345',
        ])->assertOk()
            ->assertJsonPath('status', 'success');
    }
}
