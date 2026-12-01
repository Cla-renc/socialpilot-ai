<?php

namespace Tests\Feature;

use App\Jobs\RunTrendResearch;
use App\Models\Brand;
use App\Models\TrendingTopic;
use App\Models\TrendResearchJob;
use App\Models\TrendTopicSource;
use App\Models\User;
use App\Services\TrendResearchProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ProviderExecutionAndEvidenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.trends.engine_url', 'http://trend-engine:8080');
        Config::set('services.trends.internal_token', 'test-internal-token');
    }

    public function test_persists_provider_execution_evidence_and_source_metric_provenance(): void
    {
        Http::fake([
            'http://trend-engine:8080/internal/v1/research' => Http::response([
                'topics' => [[
                    'title' => 'Creator Analytics Shift',
                    'category' => 'educational',
                    'relevance_score' => 89,
                    'relevance_reason' => 'Matches brand analytics niche.',
                    'opportunity_score' => 83,
                    'sources' => [
                        [
                            'source_key' => 'youtube',
                            'source_name' => 'YouTube Data API (Creator Lab)',
                            'source_item_id' => 'yt_vid_999',
                            'title' => 'Creator Analytics Deep Dive',
                            'url' => 'https://www.youtube.com/watch?v=yt_vid_999',
                            'published_at' => '2026-11-30T10:00:00Z',
                            'collected_at' => '2026-12-01T08:00:00Z',
                            'provider_execution_id' => 'research-1:youtube',
                            'evidence' => 'Engagement: 12,000 views, 850 likes, 42 comments.',
                            'metrics' => ['views' => 12000, 'likes' => 850, 'comments' => 42],
                            'metric_units' => ['views' => 'views', 'likes' => 'likes', 'comments' => 'comments'],
                        ],
                        [
                            'source_key' => 'reddit',
                            'source_name' => 'Reddit API (r/analytics)',
                            'source_item_id' => 'rd_post_42',
                            'title' => 'How creators track retention in 2026',
                            'url' => 'https://www.reddit.com/r/analytics/comments/rd_post_42',
                            'published_at' => '2026-11-30T12:00:00Z',
                            'collected_at' => '2026-12-01T08:00:00Z',
                            'provider_execution_id' => 'research-1:reddit',
                            'evidence' => 'Community discussion on retention.',
                            'metrics' => ['likes' => 210, 'comments' => 35],
                            'metric_units' => ['likes' => 'upvotes', 'comments' => 'comments'],
                        ],
                        [
                            'source_key' => 'rss',
                            'source_name' => 'Tech Feed',
                            'source_item_id' => 'guid-rss-1',
                            'title' => 'Creator economy metrics report',
                            'url' => 'https://news.example.test/creator-metrics',
                            'published_at' => null,
                            'collected_at' => '2026-12-01T08:00:00Z',
                            'provider_execution_id' => 'research-1:rss',
                            'evidence' => 'Editorial summary.',
                            'metrics' => [],
                            'metric_units' => [],
                        ],
                    ],
                ]],
                'sources' => [
                    [
                        'research_job_id' => 1,
                        'provider_id' => 'youtube',
                        'source_key' => 'youtube',
                        'source_name' => 'YouTube Data API',
                        'correlation_id' => 'research-1:youtube',
                        'started_at' => '2026-12-01T08:00:00Z',
                        'completed_at' => '2026-12-01T08:00:01Z',
                        'duration_ms' => 420.5,
                        'status' => 'succeeded',
                        'execution_status' => 'succeeded',
                        'execution_attempted' => true,
                        'live_or_mocked' => 'mocked',
                        'configuration_status' => 'configured',
                        'authorization_status' => 'not_required',
                        'result_count' => 1,
                        'error_category' => null,
                        'sanitized_error' => null,
                        'message' => null,
                    ],
                    [
                        'research_job_id' => 1,
                        'provider_id' => 'reddit',
                        'source_key' => 'reddit',
                        'source_name' => 'Reddit API',
                        'correlation_id' => 'research-1:reddit',
                        'started_at' => '2026-12-01T08:00:01Z',
                        'completed_at' => '2026-12-01T08:00:02Z',
                        'duration_ms' => 310.0,
                        'status' => 'succeeded',
                        'execution_status' => 'succeeded',
                        'execution_attempted' => true,
                        'live_or_mocked' => 'mocked',
                        'configuration_status' => 'configured',
                        'authorization_status' => 'authorized',
                        'result_count' => 1,
                        'error_category' => null,
                        'sanitized_error' => null,
                        'message' => null,
                    ],
                    [
                        'research_job_id' => 1,
                        'provider_id' => 'rss',
                        'source_key' => 'rss',
                        'source_name' => 'Configured RSS feeds',
                        'correlation_id' => 'research-1:rss',
                        'started_at' => '2026-12-01T08:00:02Z',
                        'completed_at' => '2026-12-01T08:00:02Z',
                        'duration_ms' => 95.2,
                        'status' => 'succeeded',
                        'execution_status' => 'succeeded',
                        'execution_attempted' => true,
                        'live_or_mocked' => 'live',
                        'configuration_status' => 'configured',
                        'authorization_status' => 'not_required',
                        'result_count' => 1,
                        'error_category' => null,
                        'sanitized_error' => null,
                        'message' => null,
                    ],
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
            'criteria_hash' => hash('sha256', 'evidence-test'),
            'filters' => ['days' => 30, 'sources' => ['youtube', 'reddit', 'rss']],
        ]);

        app(TrendResearchProcessor::class)->processJob($job);
        $job->refresh();

        $this->assertSame('completed', $job->status);
        $this->assertCount(3, $job->source_status);
        $this->assertSame(420.5, $job->source_status[0]['duration_ms']);
        $this->assertTrue($job->source_status[0]['execution_attempted']);

        $topic = TrendingTopic::query()->where('research_job_id', $job->id)->firstOrFail();

        $yt = TrendTopicSource::query()->where('trend_topic_id', $topic->id)->where('source_key', 'youtube')->firstOrFail();
        $this->assertSame('yt_vid_999', $yt->metrics['source_item_id']);
        $this->assertSame('views', $yt->metrics['units']['views']);
        $this->assertSame('research-1:youtube', $yt->metrics['provider_execution_id']);

        $rd = TrendTopicSource::query()->where('trend_topic_id', $topic->id)->where('source_key', 'reddit')->firstOrFail();
        $this->assertSame('upvotes', $rd->metrics['units']['likes']);

        $rss = TrendTopicSource::query()->where('trend_topic_id', $topic->id)->where('source_key', 'rss')->firstOrFail();
        $this->assertNull($rss->published_at);
        $this->assertArrayNotHasKey('views', $rss->metrics);

        $this->actingAs($user)
            ->get(route('brands.trends.index', $brand))
            ->assertOk()
            ->assertSee('Last run:')
            ->assertSee('421ms');
    }

    public function test_failed_job_sanitizes_bearer_and_query_string_credentials(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'running',
            'criteria_hash' => hash('sha256', 'secret-sanitize'),
            'filters' => ['days' => 30, 'sources' => ['youtube']],
        ]);

        $runner = new RunTrendResearch($job->id);
        $runner->failed(new RuntimeException(
            'HTTP error for https://example.test/v3?key=SECRET_API_KEY_123&access_token=TOK_999 with Bearer SECRET_BEARER_XYZ'
        ));

        $errorMessage = (string) $job->fresh()->error_message;
        $this->assertStringNotContainsString('SECRET_API_KEY_123', $errorMessage);
        $this->assertStringNotContainsString('TOK_999', $errorMessage);
        $this->assertStringNotContainsString('SECRET_BEARER_XYZ', $errorMessage);
        $this->assertStringContainsString('[REDACTED]', $errorMessage);
    }
}
