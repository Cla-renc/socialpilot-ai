<?php

namespace Tests\Feature;

use App\Jobs\RunTrendResearch;
use App\Models\Brand;
use App\Models\TrendingTopic;
use App\Models\TrendResearchJob;
use App\Models\TrendTopicSource;
use App\Models\User;
use App\Services\TrendSourceRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class UnifiedTrendProviderRegistryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.trends.engine_url', 'http://trend-engine:8080');
        Config::set('services.trends.internal_token', 'test-internal-token');
    }

    public function test_canonical_provider_inventory_is_consistent_with_json_contract(): void
    {
        $registry = app(TrendSourceRegistry::class);
        $definitions = $registry->definitions();
        $sources = $registry->all()->keyBy('key');

        $this->assertCount(9, $definitions);
        $this->assertCount(9, $sources);
        $this->assertSame(
            ['tiktok', 'instagram', 'facebook', 'youtube', 'x', 'reddit', 'google_trends', 'rss', 'news_api'],
            $registry->allowedSourceKeys(),
        );

        foreach (['tiktok', 'facebook', 'x'] as $restricted) {
            $this->assertSame('restricted', $sources[$restricted]['connection_status']);
            $this->assertSame('implemented', $sources[$restricted]['implementation_status']);
            $this->assertSame('never_run', $sources[$restricted]['execution_status']);
        }

        $this->assertContains($sources['instagram']['connection_status'], ['ready', 'authorization_required']);
        $this->assertSame('ready', $sources['google_trends']['connection_status']);
        $this->assertSame('never_run', $sources['google_trends']['execution_status']);
    }

    public function test_succeeded_empty_provider_is_not_treated_as_failure(): void
    {
        Http::fake([
            'http://trend-engine:8080/internal/v1/research' => Http::response([
                'topics' => [],
                'sources' => [
                    [
                        'source_key' => 'google_trends',
                        'source_name' => 'Google Trends',
                        'status' => 'succeeded_empty',
                        'execution_status' => 'succeeded_empty',
                        'result_count' => 0,
                    ],
                ],
                'result_state' => 'no_relevant_topics',
            ], 200),
        ]);

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'empty-success'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        (new RunTrendResearch($job->id))->handle();

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertSame('no_relevant_topics', $job->result_state);
        $this->assertSame(['google_trends'], $job->provider_summary['zero_results']);
        $this->assertSame([], $job->provider_summary['failed']);
        $this->assertDatabaseHas('trend_sources', [
            'source_key' => 'google_trends',
            'connection_status' => 'ready',
        ]);
    }

    public function test_partial_success_with_timed_out_and_restricted_providers_preserves_valid_topics(): void
    {
        Http::fake([
            'http://trend-engine:8080/internal/v1/research' => Http::response([
                'topics' => [[
                    'title' => 'AI Video Workflows',
                    'category' => 'educational',
                    'relevance_score' => 84,
                    'relevance_reason' => 'Matches brand keywords.',
                    'opportunity_score' => 79,
                    'sources' => [
                        [
                            'source_key' => 'google_trends',
                            'source_name' => 'Google Trends',
                            'title' => 'AI Video Workflows',
                            'url' => 'https://trends.google.com/trends/explore?q=ai+video',
                            'evidence' => 'Search volume: 50,000+',
                            'metrics' => ['interest' => 50000],
                        ],
                        [
                            'source_key' => 'google_trends',
                            'source_name' => 'Google Trends',
                            'title' => 'Duplicate URL should deduplicate',
                            'url' => 'https://trends.google.com/trends/explore?q=ai+video',
                            'evidence' => 'Duplicate',
                            'metrics' => [],
                        ],
                    ],
                ]],
                'sources' => [
                    ['source_key' => 'google_trends', 'source_name' => 'Google Trends', 'status' => 'succeeded', 'result_count' => 1],
                    ['source_key' => 'youtube', 'source_name' => 'YouTube Data API', 'status' => 'timed_out', 'message' => 'YouTube request timed out.', 'result_count' => 0],
                    ['source_key' => 'tiktok', 'source_name' => 'TikTok Research API', 'status' => 'restricted', 'message' => 'Restricted under $0 policy.', 'result_count' => 0],
                ],
                'result_state' => 'success',
            ], 200),
        ]);

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'partial-timeout-restricted'),
            'filters' => ['days' => 30, 'sources' => ['google_trends', 'youtube', 'tiktok']],
        ]);

        (new RunTrendResearch($job->id))->handle();

        $job->refresh();
        $this->assertSame('partial', $job->status);
        $this->assertSame(['google_trends'], $job->provider_summary['returned_results']);
        $this->assertSame(['youtube'], $job->provider_summary['timed_out']);
        $this->assertSame(['tiktok'], $job->provider_summary['restricted']);

        $topic = TrendingTopic::query()->where('research_job_id', $job->id)->firstOrFail();
        $this->assertSame(1, TrendTopicSource::query()->where('trend_topic_id', $topic->id)->count());

        $this->assertDatabaseHas('trend_sources', ['source_key' => 'youtube', 'connection_status' => 'error']);
        $this->assertDatabaseHas('trend_sources', ['source_key' => 'tiktok', 'connection_status' => 'restricted']);
    }

    public function test_invalid_provider_response_is_rejected_by_validator(): void
    {
        Http::fake([
            'http://trend-engine:8080/internal/v1/research' => Http::response([
                'topics' => [],
                'sources' => [
                    ['source_key' => 'google_trends', 'status' => 'fabricated_invalid_status'],
                ],
            ], 200),
        ]);

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'invalid-payload'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $this->expectException(ValidationException::class);
        (new RunTrendResearch($job->id))->handle();
    }

    public function test_tenant_isolation_blocks_foreign_access_to_status_and_run_endpoints(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $brand = Brand::factory()->for($owner)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $owner->id,
            'brand_id' => $brand->id,
            'status' => 'queued',
            'criteria_hash' => hash('sha256', 'tenant-iso'),
            'filters' => ['days' => 30, 'sources' => ['google_trends']],
        ]);

        $this->actingAs($intruder)
            ->getJson(route('brands.trends.status', $brand))
            ->assertNotFound();

        $this->actingAs($intruder)
            ->postJson(route('brands.trends.run', [$brand, $job]))
            ->assertNotFound();

        $this->actingAs($intruder)
            ->getJson("/api/v1/brands/{$brand->id}/trends/sources")
            ->assertNotFound();
    }

    public function test_dashboard_renders_truthful_provider_state_labels(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();

        $this->actingAs($user)
            ->get(route('brands.trends.index', $brand))
            ->assertOk()
            ->assertSee('TikTok Research API')
            ->assertSee('Instagram Platform API')
            ->assertSee('Facebook Graph API')
            ->assertSee('X API v2')
            ->assertSee('Restricted access')
            ->assertSee('Ready (not yet queried)');
    }
}
