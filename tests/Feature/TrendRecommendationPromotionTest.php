<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\BrandContentDraft;
use App\Models\ContentRevision;
use App\Models\ContentTrendSource;
use App\Models\ContentVariation;
use App\Models\TrendingTopic;
use App\Models\TrendRecommendation;
use App\Models\TrendResearchJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrendRecommendationPromotionTest extends TestCase
{
    use RefreshDatabase;

    private function createFixtures(User $user, Brand $brand, string $topicTitle = 'Autonomous AI Agents'): array
    {
        $job = TrendResearchJob::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'status' => 'completed',
            'criteria_hash' => hash('sha256', 'promote-test-' . uniqid()),
            'filters' => ['sources' => ['youtube', 'reddit']],
        ]);

        $topic = TrendingTopic::query()->create([
            'brand_id' => $brand->id,
            'research_job_id' => $job->id,
            'title' => $topicTitle,
            'normalized_title' => strtolower($topicTitle),
            'category' => 'technology',
            'relevance_score' => 88,
            'relevance_reason' => 'Direct match for brand tech niche.',
            'opportunity_score' => 92,
            'momentum' => 'growing',
            'researched_at' => now(),
        ]);

        $recommendation = TrendRecommendation::query()->create([
            'brand_id' => $brand->id,
            'trend_topic_id' => $topic->id,
            'cluster_id' => 'cluster_agent_01',
            'score' => 91,
            'relevance_classification' => 'direct',
            'explanation' => [
                'why_it_matters' => 'Autonomous agents represent a paradigm shift for B2B operations.',
                'audience_interest' => 'CTOs and senior developers optimizing operations.',
                'timeliness_and_evidence' => 'Verified across 5 active discussions.',
            ],
            'content_package' => [
                'recommended_angle' => 'How autonomous agents replace repetitive workflow tasks without replacing engineers.',
                'alternative_hooks' => [
                    'Hook 1: The era of manual pipelines is ending.',
                    'Hook 2: Stop building brittle cron jobs.',
                    'Hook 3: 3 ways agents change architecture.',
                ],
                'draft_caption' => "Autonomous agent orchestration is transforming how modern engineering teams operate.\n\nHere is how to approach it sustainably.",
                'suggested_format' => 'carousel',
                'call_to_action' => 'Save this post and comment your current stack.',
                'hashtags' => ['#ai', '#devops', '#automation', '#tech'],
                'platform_concepts' => [
                    'linkedin' => ['angle' => 'Engineering leadership perspective'],
                    'x' => ['angle' => 'Thread breakdown'],
                ],
            ],
            'target_platform' => 'linkedin',
            'suggested_format' => 'carousel',
            'status' => 'generated',
        ]);

        return [$job, $topic, $recommendation];
    }

    public function test_successful_promotion_creates_draft_and_marks_recommendation_as_used(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft",
            [
                'platform' => 'linkedin',
                'format' => 'carousel',
                'title' => 'Autonomous Agents Blueprint',
            ]
        );

        $response->assertStatus(201)
            ->assertJsonPath('already_promoted', false)
            ->assertJsonPath('message', 'Recommendation successfully promoted to draft.')
            ->assertJsonPath('data.title', 'Autonomous Agents Blueprint')
            ->assertJsonPath('data.platform', 'linkedin')
            ->assertJsonPath('data.content_format', 'carousel')
            ->assertJsonPath('data.recommendation_id', $rec->id)
            ->assertJsonPath('recommendation.status', 'used')
            ->assertJsonPath('recommendation.is_promoted', true);

        $draftId = $response->json('data.id');
        $this->assertNotNull($draftId);

        // Verify draft in database
        $this->assertDatabaseHas('brand_content_drafts', [
            'id' => $draftId,
            'brand_id' => $brand->id,
            'recommendation_id' => $rec->id,
            'title' => 'Autonomous Agents Blueprint',
            'status' => 'draft',
            'platform' => 'linkedin',
        ]);

        // Verify recommendation updated
        $rec->refresh();
        $this->assertEquals('used', $rec->status);
        $this->assertEquals($draftId, $rec->promoted_draft_id);
    }

    public function test_duplicate_promotion_returns_200_with_existing_draft(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        // First promotion
        $firstResponse = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );
        $firstResponse->assertStatus(201);
        $draftId = $firstResponse->json('data.id');

        // Second promotion attempt (idempotent duplicate)
        $secondResponse = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $secondResponse->assertStatus(200)
            ->assertJsonPath('already_promoted', true)
            ->assertJsonPath('message', 'Recommendation has already been promoted to a draft.')
            ->assertJsonPath('data.id', $draftId);

        // Verify no duplicate draft was created
        $this->assertEquals(1, BrandContentDraft::where('recommendation_id', $rec->id)->count());
    }

    public function test_cross_tenant_promotion_is_rejected_with_404(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        [$job, $topic, $rec] = $this->createFixtures($owner, $brand);

        // Intruder tries to promote owner's recommendation
        $response = $this->actingAs($intruder)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(404);
        $this->assertEquals(0, BrandContentDraft::count());
    }

    public function test_invalid_recommendation_or_brand_mismatch_returns_404(): void
    {
        $user = User::factory()->create();
        $brand1 = Brand::factory()->create(['user_id' => $user->id]);
        $brand2 = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand1);

        // Requesting under brand2 for rec owned by brand1
        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand2->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(404);
    }

    public function test_empty_content_package_returns_validation_error(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $rec->update(['content_package' => []]);

        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['recommendation']);
    }

    public function test_dismissed_recommendation_can_be_promoted(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $rec->update(['status' => 'dismissed']);

        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(201)
            ->assertJsonPath('already_promoted', false)
            ->assertJsonPath('recommendation.status', 'used');

        $rec->refresh();
        $this->assertEquals('used', $rec->status);
    }

    public function test_promotion_creates_content_revision_with_correct_action(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(201);
        $draftId = $response->json('data.id');

        $this->assertDatabaseHas('content_revisions', [
            'draft_id' => $draftId,
            'user_id' => $user->id,
            'revision_number' => 1,
            'action' => 'promoted_from_trend_recommendation',
        ]);
    }

    public function test_promotion_creates_content_trend_source_link(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(201);
        $draftId = $response->json('data.id');

        $this->assertDatabaseHas('content_trend_sources', [
            'draft_id' => $draftId,
            'trending_topic_id' => $topic->id,
            'relationship_type' => 'primary',
        ]);
    }

    public function test_promotion_creates_content_variations_from_alternative_hooks(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(201);
        $draftId = $response->json('data.id');

        // Alternative hooks count = 3 in fixtures
        $variationsCount = ContentVariation::where('draft_id', $draftId)->count();
        $this->assertEquals(3, $variationsCount);

        $this->assertDatabaseHas('content_variations', [
            'draft_id' => $draftId,
            'style' => 'contrarian_hook',
            'hook' => 'Hook 1: The era of manual pipelines is ending.',
        ]);
    }

    public function test_promoted_draft_has_provenance_metadata(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $response = $this->actingAs($user)->postJson(
            "/api/v1/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $response->assertStatus(201);
        $draft = BrandContentDraft::find($response->json('data.id'));

        $this->assertEquals($rec->id, $draft->recommendation_id);
        $this->assertEquals($rec->id, $draft->metadata['source_recommendation_id']);
        $this->assertEquals($topic->id, $draft->metadata['trend_topic_id']);
        $this->assertEquals('cluster_agent_01', $draft->metadata['cluster_id']);
        $this->assertEquals('direct', $draft->metadata['relevance_classification']);
        $this->assertEquals(91, $draft->metadata['relevance_score']);
    }

    public function test_blade_web_route_promotes_and_redirects_to_draft(): void
    {
        $user = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $user->id]);
        [$job, $topic, $rec] = $this->createFixtures($user, $brand);

        $response = $this->actingAs($user)->post(
            "/brands/{$brand->id}/recommendations/{$rec->id}/promote-to-draft"
        );

        $rec->refresh();
        $this->assertEquals('used', $rec->status);
        $this->assertNotNull($rec->promoted_draft_id);

        $response->assertRedirect("/brands/{$brand->id}/content/{$rec->promoted_draft_id}");
    }
}
