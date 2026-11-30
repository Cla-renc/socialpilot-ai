<?php

namespace Tests\Feature;

use App\Models\AutopilotSetting;
use App\Models\Brand;
use App\Models\BrandContentDraft;
use App\Models\BrandPost;
use App\Models\ScheduledPost;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\DashboardEventNotification;
use App\Services\ContentSchedulingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SchedulingIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->brand = Brand::factory()->create(['user_id' => $this->user->id]);
    }

    /**
     * Helper to create a valid test draft.
     */
    protected function createDraft(?string $title = null, ?string $content = null): BrandContentDraft
    {
        return BrandContentDraft::create([
            'brand_id' => $this->brand->id,
            'user_id'  => $this->user->id,
            'title'    => $title ?: 'Idempotency Test Draft',
            'prompt'   => 'Draft prompt',
            'body'     => $content ?: 'Content for idempotency testing.',
            'content'  => $content ?: 'Content for idempotency testing.',
            'status'   => 'draft',
        ]);
    }

    /**
     * Scenario 1: First scheduling request creates one scheduled post.
     */
    public function test_01_first_scheduling_request_creates_one_scheduled_post(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');

        $response = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id' => $draft->id,
                'platform'         => 'instagram',
                'title'            => 'Initial Post',
                'content'          => 'Initial content',
                'scheduled_at'     => $scheduledAt,
                'timezone'         => 'UTC',
                'status'           => 'scheduled',
            ]
        );

        $response->assertStatus(201);
        $this->assertFalse($response->json('idempotent_replay', false));
        $this->assertEquals(1, ScheduledPost::where('brand_id', $this->brand->id)->count());

        $post = ScheduledPost::first();
        $this->assertNotNull($post->idempotency_key);
        $this->assertNotNull($post->request_hash);
        $this->assertEquals('scheduled', $post->status);
    }

    /**
     * Scenario 2: Sequential identical request returns original post (replay).
     */
    public function test_02_sequential_identical_request_returns_original_post(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'linkedin',
            'title'            => 'Sequential Test Post',
            'content'          => 'Sequential content',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
            'status'           => 'scheduled',
        ];

        // First request
        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res1->assertStatus(201);
        $postId = $res1->json('data.id');

        // Second identical request
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res2->assertStatus(200);
        $this->assertTrue($res2->json('idempotent_replay'));
        $this->assertEquals('true', $res2->headers->get('X-Idempotency-Replay'));
        $this->assertEquals($postId, $res2->json('data.id'));

        // Verify exactly one post exists in the database
        $this->assertEquals(1, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 3: Same explicit key + same payload returns original post.
     */
    public function test_03_same_explicit_key_and_same_payload_returns_original_post(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(3)->format('Y-m-d H:i:s');
        $idempotencyKey = 'explicit-uuid-key-001';
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'facebook',
            'title'            => 'Explicit Key Post',
            'content'          => 'Explicit key content',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
            'status'           => 'scheduled',
        ];

        $res1 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", $payload);

        $res1->assertStatus(201);
        $postId = $res1->json('data.id');

        // Replay with identical explicit key and payload
        $res2 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", $payload);

        $res2->assertStatus(200);
        $this->assertTrue($res2->json('idempotent_replay'));
        $this->assertEquals($postId, $res2->json('data.id'));
        $this->assertEquals(1, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 4: Same explicit key + different payload returns HTTP 409.
     */
    public function test_04_same_explicit_key_and_different_payload_returns_409_conflict(): void
    {
        $draft1 = $this->createDraft('Draft 1', 'Content 1');
        $draft2 = $this->createDraft('Draft 2', 'Content 2');
        $scheduledAt = Carbon::now()->addDays(3)->format('Y-m-d H:i:s');
        $idempotencyKey = 'explicit-conflict-key-002';

        $payload1 = [
            'content_draft_id' => $draft1->id,
            'platform'         => 'facebook',
            'title'            => 'Original Payload',
            'content'          => 'Content 1',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
        ];

        $payload2 = [
            'content_draft_id' => $draft2->id,
            'platform'         => 'facebook',
            'title'            => 'Different Payload',
            'content'          => 'Content 2',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
        ];

        // First succeeds
        $res1 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", $payload1);
        $res1->assertStatus(201);

        // Second with different payload triggers 409 Conflict
        $res2 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", $payload2);

        $res2->assertStatus(409);
        $this->assertEquals(1, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 5: Concurrent identical requests create only one post.
     */
    public function test_05_concurrent_identical_requests_create_only_one_post(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');
        $idempotencyKey = 'concurrency-race-key-005';
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'linkedin',
            'title'            => 'Concurrency Test',
            'content'          => 'Content for race condition test',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
            'is_explicit_idempotency_key' => true,
            'idempotency_key'  => $idempotencyKey,
        ];

        $service = app(ContentSchedulingService::class);

        // Simulate winner of the race
        $post1 = $service->schedulePost($this->user, $this->brand, $payload);
        $this->assertTrue($post1->wasRecentlyCreated);

        // Simulate second concurrent call where the unique key already exists in DB
        $post2 = $service->schedulePost($this->user, $this->brand, $payload);
        $this->assertFalse($post2->wasRecentlyCreated);
        $this->assertEquals($post1->id, $post2->id);

        $this->assertEquals(1, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 6: Identical requests without explicit key use fallback fingerprint.
     */
    public function test_06_identical_requests_without_explicit_key_use_fallback_fingerprint(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(4)->format('Y-m-d H:i:s');
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'instagram',
            'title'            => 'Fallback Fingerprint Post',
            'content'          => 'Content',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
        ];

        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res1->assertStatus(201);
        $post = ScheduledPost::first();

        // 64-char SHA256 hex string generated from brand, draft, platform, scheduled_at
        $this->assertEquals(64, strlen($post->idempotency_key));

        // Subsequent identical request matches the fallback fingerprint
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res2->assertStatus(200);
        $this->assertTrue($res2->json('idempotent_replay'));
        $this->assertEquals($post->id, $res2->json('data.id'));
    }

    /**
     * Scenario 7: Same draft on different platforms allowed.
     */
    public function test_07_same_draft_on_different_platforms_allowed(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');

        // Schedule draft for LinkedIn
        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id' => $draft->id,
                'platform'         => 'linkedin',
                'title'            => 'LinkedIn Post',
                'content'          => 'Content for LinkedIn',
                'scheduled_at'     => $scheduledAt,
                'timezone'         => 'UTC',
            ]
        );
        $res1->assertStatus(201);

        // Schedule same draft for Facebook at the same scheduled time
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id' => $draft->id,
                'platform'         => 'facebook',
                'title'            => 'Facebook Post',
                'content'          => 'Content for Facebook',
                'scheduled_at'     => $scheduledAt,
                'timezone'         => 'UTC',
            ]
        );
        $res2->assertStatus(201);

        $this->assertEquals(2, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 8: Same draft at different scheduled times allowed.
     */
    public function test_08_same_draft_at_different_scheduled_times_allowed(): void
    {
        $draft = $this->createDraft();
        $time1 = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');
        $time2 = Carbon::now()->addDays(4)->format('Y-m-d H:i:s');

        // Schedule for time 1
        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id' => $draft->id,
                'platform'         => 'tiktok',
                'title'            => 'TikTok Part 1',
                'content'          => 'Content',
                'scheduled_at'     => $time1,
                'timezone'         => 'UTC',
            ]
        );
        $res1->assertStatus(201);

        // Schedule same draft and platform for time 2 (distinct scheduling intent)
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id' => $draft->id,
                'platform'         => 'tiktok',
                'title'            => 'TikTok Part 2',
                'content'          => 'Content',
                'scheduled_at'     => $time2,
                'timezone'         => 'UTC',
            ]
        );
        $res2->assertStatus(201);

        $this->assertEquals(2, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 9: Different social accounts independently schedulable.
     */
    public function test_09_different_social_accounts_independently_schedulable(): void
    {
        $account1 = SocialAccount::create([
            'brand_id'            => $this->brand->id,
            'user_id'             => $this->user->id,
            'provider'            => 'instagram',
            'provider_account_id' => 'ig-acct-1',
            'display_name'        => 'Account 1',
            'status'              => 'connected',
        ]);

        $account2 = SocialAccount::create([
            'brand_id'            => $this->brand->id,
            'user_id'             => $this->user->id,
            'provider'            => 'instagram',
            'provider_account_id' => 'ig-acct-2',
            'display_name'        => 'Account 2',
            'status'              => 'connected',
        ]);

        $time1 = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');

        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'platform'          => 'instagram',
                'social_account_id' => $account1->id,
                'title'             => 'Post for Account 1',
                'content'           => 'Content 1',
                'scheduled_at'      => $time1,
                'timezone'          => 'UTC',
            ]
        );
        $res1->assertStatus(201);

        // Schedulable for account 2 independently at a separate slot
        $time2 = Carbon::now()->addDays(2)->addHours(2)->format('Y-m-d H:i:s');
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'platform'          => 'instagram',
                'social_account_id' => $account2->id,
                'title'             => 'Post for Account 2',
                'content'           => 'Content 2',
                'scheduled_at'      => $time2,
                'timezone'          => 'UTC',
            ]
        );
        $res2->assertStatus(201);

        $this->assertEquals(2, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 10: Cancelled post can be rescheduled.
     */
    public function test_10_cancelled_post_can_be_rescheduled(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(3)->format('Y-m-d H:i:s');
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'linkedin',
            'title'            => 'Cancellable Post',
            'content'          => 'Content to cancel',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
        ];

        // 1. Create post
        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res1->assertStatus(201);
        $postId = $res1->json('data.id');

        // 2. Cancel the post
        $cancelRes = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/scheduled-posts/{$postId}/cancel",
            ['reason' => 'Schedule changed']
        );
        $cancelRes->assertOk();
        $this->assertEquals('cancelled', ScheduledPost::find($postId)->status);

        // 3. Reschedule the same draft and slot
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res2->assertStatus(201);
        $newPostId = $res2->json('data.id');

        $this->assertNotEquals($postId, $newPostId);
        $this->assertEquals('scheduled', ScheduledPost::find($newPostId)->status);
        $this->assertEquals(2, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 11: New scheduling intent not treated as duplicate.
     */
    public function test_11_new_scheduling_intent_not_treated_as_duplicate(): void
    {
        $draft1 = $this->createDraft('Campaign 1', 'Offer 1');
        $draft2 = $this->createDraft('Campaign 2', 'Offer 2');
        $time = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');

        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id' => $draft1->id,
                'platform'         => 'facebook',
                'title'            => 'Campaign 1',
                'content'          => 'Offer 1',
                'scheduled_at'     => $time,
                'timezone'         => 'UTC',
            ]
        );
        $res1->assertStatus(201);

        // Different draft on another platform is distinct intent
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id' => $draft2->id,
                'platform'         => 'instagram',
                'title'            => 'Campaign 2',
                'content'          => 'Offer 2',
                'scheduled_at'     => $time,
                'timezone'         => 'UTC',
            ]
        );
        $res2->assertStatus(201);

        $this->assertEquals(2, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 12: Cross-tenant isolation (cannot access other brand's post, independent idempotency keys).
     */
    public function test_12_cross_tenant_isolation_independent_idempotency_keys(): void
    {
        $otherUser = User::factory()->create();
        $otherBrand = Brand::factory()->create(['user_id' => $otherUser->id]);

        $sharedKey = 'shared-tenant-idempotency-key-012';
        $scheduledAt = Carbon::now()->addDays(3)->format('Y-m-d H:i:s');

        // Tenant 1 schedules using sharedKey
        $res1 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $sharedKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", [
                'platform'     => 'linkedin',
                'title'        => 'Tenant 1 Post',
                'content'      => 'Tenant 1 content',
                'scheduled_at' => $scheduledAt,
                'timezone'     => 'UTC',
            ]);
        $res1->assertStatus(201);

        // Tenant 2 schedules using the same explicit idempotency key for their brand
        $res2 = $this->actingAs($otherUser, 'sanctum')
            ->withHeader('Idempotency-Key', $sharedKey)
            ->postJson("/api/v1/brands/{$otherBrand->id}/scheduled-posts", [
                'platform'     => 'linkedin',
                'title'        => 'Tenant 2 Post',
                'content'      => 'Tenant 2 content',
                'scheduled_at' => $scheduledAt,
                'timezone'     => 'UTC',
            ]);
        $res2->assertStatus(201);

        // Both posts exist independently
        $this->assertEquals(1, ScheduledPost::where('brand_id', $this->brand->id)->count());
        $this->assertEquals(1, ScheduledPost::where('brand_id', $otherBrand->id)->count());
        $this->assertNotEquals($res1->json('data.id'), $res2->json('data.id'));
    }

    /**
     * Scenario 13: Retry after simulated timeout does not duplicate.
     */
    public function test_13_retry_after_simulated_timeout_does_not_duplicate(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');
        $idempotencyKey = 'timeout-retry-uuid-013';
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'youtube',
            'title'            => 'Timeout Test Post',
            'content'          => 'Content',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
        ];

        // First attempt (client supposedly drops connection right after response sent)
        $res1 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", $payload);
        $res1->assertStatus(201);
        $postId = $res1->json('data.id');

        // Client retry of the same request
        $res2 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", $payload);
        $res2->assertStatus(200);
        $this->assertTrue($res2->json('idempotent_replay'));
        $this->assertEquals($postId, $res2->json('data.id'));

        $this->assertEquals(1, ScheduledPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 14: Duplicate requests do not create duplicate notifications.
     */
    public function test_14_duplicate_requests_do_not_create_duplicate_notifications(): void
    {
        Notification::fake();

        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'linkedin',
            'title'            => 'Notification Check Post',
            'content'          => 'Content',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
        ];

        // Request 1
        $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        )->assertStatus(201);

        // Request 2 (replay)
        $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        )->assertStatus(200);

        // Notification must have been dispatched exactly once
        Notification::assertSentToTimes($this->user, DashboardEventNotification::class, 1);
    }

    /**
     * Scenario 15: Duplicate requests do not create duplicate calendar-sync entries.
     */
    public function test_15_duplicate_requests_do_not_create_duplicate_calendar_sync_entries(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');
        $payload = [
            'content_draft_id' => $draft->id,
            'platform'         => 'facebook',
            'title'            => 'Calendar Sync Post',
            'content'          => 'Calendar content',
            'scheduled_at'     => $scheduledAt,
            'timezone'         => 'UTC',
        ];

        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res1->assertStatus(201);

        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res2->assertStatus(200);

        // BrandPost (Phase 4 calendar sync) count must be exactly 1
        $this->assertEquals(1, BrandPost::where('brand_id', $this->brand->id)->count());
    }

    /**
     * Scenario 16: Existing approval requirements remain intact.
     */
    public function test_16_existing_approval_requirements_remain_intact(): void
    {
        // Configure autopilot settings to require approval
        AutopilotSetting::create([
            'brand_id'          => $this->brand->id,
            'user_id'           => $this->user->id,
            'requires_approval' => true,
        ]);

        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(3)->format('Y-m-d H:i:s');
        $payload = [
            'content_draft_id'  => $draft->id,
            'platform'          => 'linkedin',
            'title'             => 'Approval Required Post',
            'content'           => 'Content needing review',
            'scheduled_at'      => $scheduledAt,
            'timezone'          => 'UTC',
            'requires_approval' => true,
        ];

        $res1 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res1->assertStatus(201);
        $this->assertEquals('awaiting_approval', $res1->json('data.status'));
        $this->assertTrue($res1->json('data.requires_approval'));
        $this->assertFalse($res1->json('data.is_approved'));

        // Idempotent retry preserves awaiting_approval status
        $res2 = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            $payload
        );
        $res2->assertStatus(200);
        $this->assertTrue($res2->json('idempotent_replay'));
        $this->assertEquals('awaiting_approval', $res2->json('data.status'));
    }

    /**
     * Scenario 17: Pending-approval posts remain ineligible for publishing.
     */
    public function test_17_pending_approval_posts_remain_ineligible_for_publishing(): void
    {
        $draft = $this->createDraft();
        $scheduledAt = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');

        $res = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'content_draft_id'  => $draft->id,
                'platform'          => 'instagram',
                'title'             => 'Pending Approval Post',
                'content'           => 'Draft content',
                'scheduled_at'      => $scheduledAt,
                'timezone'          => 'UTC',
                'requires_approval' => true,
            ]
        );
        $res->assertStatus(201);
        $postId = $res->json('data.id');
        $post = ScheduledPost::find($postId);

        // Verification of publishing eligibility:
        // A post is only eligible if status == 'scheduled' AND is_approved == true (or not requiring approval)
        $isEligible = ($post->status === 'scheduled') && (!$post->requires_approval || $post->is_approved);
        $this->assertFalse($isEligible);
        $this->assertEquals('awaiting_approval', $post->status);
        $this->assertFalse($post->is_approved);

        // Approve the post
        $service = app(ContentSchedulingService::class);
        $approvedPost = $service->approveScheduledPost($post, $this->user);

        // After approval, it is now eligible when scheduled_at arrives
        $this->assertEquals('scheduled', $approvedPost->status);
        $this->assertTrue($approvedPost->is_approved);
        $isEligibleNow = ($approvedPost->status === 'scheduled') && (!$approvedPost->requires_approval || $approvedPost->is_approved);
        $this->assertTrue($isEligibleNow);
    }

    /**
     * Scenario 18: Existing scheduling authorization and validation continue to pass.
     */
    public function test_18_existing_scheduling_authorization_and_validation_continue_to_pass(): void
    {
        // 1. Past date validation
        $pastDate = Carbon::now()->subDay()->format('Y-m-d H:i:s');
        $resPast = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$this->brand->id}/scheduled-posts",
            [
                'platform'     => 'facebook',
                'title'        => 'Past Post',
                'content'      => 'Content in past',
                'scheduled_at' => $pastDate,
            ]
        );
        $resPast->assertStatus(422);

        // 2. Unauthorized user cannot schedule for another user's brand
        $otherUser = User::factory()->create();
        $otherBrand = Brand::factory()->create(['user_id' => $otherUser->id]);
        $futureDate = Carbon::now()->addDays(2)->format('Y-m-d H:i:s');

        $resUnauth = $this->actingAs($this->user, 'sanctum')->postJson(
            "/api/v1/brands/{$otherBrand->id}/scheduled-posts",
            [
                'platform'     => 'facebook',
                'title'        => 'Unauthorized Post',
                'content'      => 'Content',
                'scheduled_at' => $futureDate,
            ]
        );
        $resUnauth->assertStatus(403);

        // 3. Invalid idempotency key format (> 255 chars)
        $invalidKey = str_repeat('a', 256);
        $resInvalidKey = $this->actingAs($this->user, 'sanctum')
            ->withHeader('Idempotency-Key', $invalidKey)
            ->postJson("/api/v1/brands/{$this->brand->id}/scheduled-posts", [
                'platform'     => 'facebook',
                'title'        => 'Invalid Key Post',
                'content'      => 'Content',
                'scheduled_at' => $futureDate,
            ]);
        $resInvalidKey->assertStatus(422);
    }
}
