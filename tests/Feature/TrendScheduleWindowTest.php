<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\BrandTrendPreference;
use App\Models\TrendResearchJob;
use App\Models\User;
use App\Services\TrendResearchProcessor;
use App\Services\TrendResearchService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TrendScheduleWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Config::set('services.trends.schedule_grace_minutes', 120);
        Config::set('services.trends.engine_url', 'http://trend-engine:8080');
        Config::set('services.trends.internal_token', 'test-internal-token');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_exact_scheduled_minute_queues_research_job(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 9, 0, 0, 'UTC'));

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        BrandTrendPreference::query()->create([
            'brand_id' => $brand->id,
            'research_frequency' => 'daily',
            'research_time' => '09:00:00',
            'timezone' => 'UTC',
        ]);

        Artisan::call('trends:schedule');

        $this->assertSame(1, TrendResearchJob::query()->where('brand_id', $brand->id)->count());
        $job = TrendResearchJob::query()->where('brand_id', $brand->id)->firstOrFail();
        $this->assertSame('schedule', $job->filters['trigger'] ?? null);
        $this->assertSame("{$brand->id}:daily:2026-12-07_09:00", $job->filters['schedule_window'] ?? null);
    }

    public function test_delayed_invocation_within_grace_window_queues_once_and_ignores_duplicates(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 9, 47, 0, 'UTC'));

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        BrandTrendPreference::query()->create([
            'brand_id' => $brand->id,
            'research_frequency' => 'daily',
            'research_time' => '09:00:00',
            'timezone' => 'UTC',
        ]);

        Artisan::call('trends:schedule');
        Artisan::call('trends:schedule');

        // Even if cache is cleared, DB schedule_window identity prevents duplicate job creation
        Cache::flush();
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 10, 15, 0, 'UTC'));
        Artisan::call('trends:schedule');

        $this->assertSame(1, TrendResearchJob::query()->where('brand_id', $brand->id)->count());
    }

    public function test_midnight_rollover_within_grace_window_is_honored(): void
    {
        // Scheduled for 23:55 UTC on Dec 7, invoked at 00:10 UTC on Dec 8 (15 mins late)
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 0, 10, 0, 'UTC'));

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        BrandTrendPreference::query()->create([
            'brand_id' => $brand->id,
            'research_frequency' => 'daily',
            'research_time' => '23:55:00',
            'timezone' => 'UTC',
        ]);

        Artisan::call('trends:schedule');

        $this->assertSame(1, TrendResearchJob::query()->where('brand_id', $brand->id)->count());
        $job = TrendResearchJob::query()->where('brand_id', $brand->id)->firstOrFail();
        $this->assertSame("{$brand->id}:daily:2026-12-07_23:55", $job->filters['schedule_window'] ?? null);
    }

    public function test_invocation_after_allowed_lateness_is_skipped(): void
    {
        // 121 minutes late (> 120 minute grace window)
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 11, 1, 0, 'UTC'));

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        BrandTrendPreference::query()->create([
            'brand_id' => $brand->id,
            'research_frequency' => 'daily',
            'research_time' => '09:00:00',
            'timezone' => 'UTC',
        ]);

        Artisan::call('trends:schedule');

        $this->assertSame(0, TrendResearchJob::query()->where('brand_id', $brand->id)->count());
    }

    public function test_brands_with_different_timezones_retain_independent_schedules(): void
    {
        // 14:15 UTC = 09:15 America/New_York (EST, UTC-5), 23:15 Asia/Tokyo (JST, UTC+9)
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 14, 15, 0, 'UTC'));

        $user = User::factory()->create();
        $nyBrand = Brand::factory()->for($user)->create(['name' => 'NY Brand']);
        $tokyoBrand = Brand::factory()->for($user)->create(['name' => 'Tokyo Brand']);

        BrandTrendPreference::query()->create([
            'brand_id' => $nyBrand->id,
            'research_frequency' => 'daily',
            'research_time' => '09:00:00',
            'timezone' => 'America/New_York',
        ]);
        BrandTrendPreference::query()->create([
            'brand_id' => $tokyoBrand->id,
            'research_frequency' => 'daily',
            'research_time' => '09:00:00',
            'timezone' => 'Asia/Tokyo',
        ]);

        Artisan::call('trends:schedule');

        $this->assertSame(1, TrendResearchJob::query()->where('brand_id', $nyBrand->id)->count());
        $this->assertSame(0, TrendResearchJob::query()->where('brand_id', $tokyoBrand->id)->count());
    }

    public function test_weekly_schedule_respects_monday_day_of_week_and_grace_window(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        BrandTrendPreference::query()->create([
            'brand_id' => $brand->id,
            'research_frequency' => 'weekly',
            'research_time' => '08:00:00',
            'timezone' => 'UTC',
        ]);

        // Wednesday Dec 9, 2026 at 08:00 UTC -> must NOT trigger weekly Monday schedule
        Carbon::setTestNow(Carbon::create(2026, 12, 9, 8, 0, 0, 'UTC'));
        Artisan::call('trends:schedule');
        $this->assertSame(0, TrendResearchJob::query()->where('brand_id', $brand->id)->count());

        // Monday Dec 7, 2026 at 08:30 UTC (30m late) -> MUST trigger
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 8, 30, 0, 'UTC'));
        Artisan::call('trends:schedule');
        $this->assertSame(1, TrendResearchJob::query()->where('brand_id', $brand->id)->count());
    }

    public function test_disabled_or_manual_schedules_are_skipped(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 9, 0, 0, 'UTC'));

        $user = User::factory()->create();
        $manualBrand = Brand::factory()->for($user)->create();
        $nullTimeBrand = Brand::factory()->for($user)->create();

        BrandTrendPreference::query()->create([
            'brand_id' => $manualBrand->id,
            'research_frequency' => 'manual',
            'research_time' => '09:00:00',
            'timezone' => 'UTC',
        ]);
        BrandTrendPreference::query()->create([
            'brand_id' => $nullTimeBrand->id,
            'research_frequency' => 'daily',
            'research_time' => null,
            'timezone' => 'UTC',
        ]);

        Artisan::call('trends:schedule');

        $this->assertSame(0, TrendResearchJob::query()->count());
    }

    public function test_manual_on_demand_research_remains_distinct_from_scheduled_research(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 9, 10, 0, 'UTC'));

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        BrandTrendPreference::query()->create([
            'brand_id' => $brand->id,
            'research_frequency' => 'daily',
            'research_time' => '09:00:00',
            'timezone' => 'UTC',
        ]);

        Artisan::call('trends:schedule');
        $scheduledJob = TrendResearchJob::query()->where('brand_id', $brand->id)->firstOrFail();
        $scheduledJob->update(['status' => 'completed', 'completed_at' => now()]);

        // Manual on-demand research with force=true creates a distinct manual job
        [$manualJob, $created] = app(TrendResearchService::class)->start($brand, $user, [
            'days' => 30,
            'force' => true,
        ]);

        $this->assertTrue($created);
        $this->assertNotSame($scheduledJob->id, $manualJob->id);
        $this->assertArrayNotHasKey('schedule_window', $manualJob->filters);
        $this->assertSame(2, TrendResearchJob::query()->where('brand_id', $brand->id)->count());
    }

    public function test_failed_scheduled_job_can_be_retried_without_creating_duplicate_and_prevents_window_duplicate(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 9, 15, 0, 'UTC'));

        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        BrandTrendPreference::query()->create([
            'brand_id' => $brand->id,
            'research_frequency' => 'daily',
            'research_time' => '09:00:00',
            'timezone' => 'UTC',
        ]);

        Artisan::call('trends:schedule');
        $job = TrendResearchJob::query()->where('brand_id', $brand->id)->firstOrFail();

        // Simulate stale running job (lease expired, attempts=1)
        $job->update([
            'status' => 'running',
            'attempts' => 1,
            'started_at' => now()->subMinutes(5),
            'lease_expires_at' => now()->subMinute(),
        ]);

        Http::fake([
            'http://trend-engine:8080/internal/v1/research' => Http::response([
                'topics' => [],
                'sources' => [['source_key' => 'google_trends', 'status' => 'succeeded_empty', 'result_count' => 0]],
                'result_state' => 'no_relevant_topics',
            ], 200),
        ]);

        // Recover & retry in-place via TrendResearchProcessor
        $summary = app(TrendResearchProcessor::class)->processPending(maxJobs: 1, maxSeconds: 18);
        $this->assertSame(1, $summary['stale_recovered']);
        $this->assertSame(1, $summary['processed']);
        $this->assertSame(2, (int) $job->fresh()->attempts);

        // Repeated schedule scan after cache flush does not create a duplicate
        Cache::flush();
        Artisan::call('trends:schedule');
        $this->assertSame(1, TrendResearchJob::query()->where('brand_id', $brand->id)->count());
    }
}
