<?php

namespace Tests\Feature\Api\V1;

use App\Models\Brand;
use App\Models\BrandContentDraft;
use App\Models\BrandMember;
use App\Models\BrandPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerOnlyRouteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createPost(User $owner, Brand $brand): BrandPost
    {
        return BrandPost::create([
            'user_id' => $owner->id,
            'brand_id' => $brand->id,
            'provider' => 'internal',
            'platform' => 'linkedin',
            'status' => 'queued',
            'content' => 'Synthetic owner-only regression test post.',
        ]);
    }

    private function createDraft(User $owner, Brand $brand): BrandContentDraft
    {
        return BrandContentDraft::create([
            'user_id' => $owner->id,
            'brand_id' => $brand->id,
            'title' => 'Synthetic Owner-Only Draft',
            'prompt' => 'Synthetic prompt',
            'body' => 'Synthetic draft body.',
            'status' => 'draft',
        ]);
    }

    public function test_brand_owner_can_access_owner_only_web_and_api_brand_routes(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);
        $draft = $this->createDraft($owner, $brand);

        $this->actingAs($owner)
            ->get("/brands/{$brand->id}")
            ->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $brand->id);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}/posts")
            ->assertOk()
            ->assertJsonPath('data.0.id', $post->id);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}/posts/{$post->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $post->id);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}/content-drafts")
            ->assertOk()
            ->assertJsonPath('data.0.id', $draft->id);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}/content-drafts/{$draft->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $draft->id);
    }

    public function test_active_brand_members_and_unrelated_users_are_denied_owner_only_web_and_api_routes(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);
        $draft = $this->createDraft($owner, $brand);

        $actors = [];
        foreach (['admin', 'editor', 'reviewer', 'viewer'] as $role) {
            $memberUser = User::factory()->create();
            BrandMember::create([
                'brand_id' => $brand->id,
                'user_id' => $memberUser->id,
                'role' => $role,
                'status' => 'active',
                'invited_by' => $owner->id,
            ]);
            $actors[$role] = $memberUser;
        }
        $actors['unrelated'] = User::factory()->create();

        foreach ($actors as $actor) {
            $this->actingAs($actor)
                ->get("/brands/{$brand->id}")
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}")
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/posts")
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/posts/{$post->id}")
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/content-drafts")
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/content-drafts/{$draft->id}")
                ->assertForbidden();
        }
    }

    public function test_unauthenticated_visitor_is_denied_on_owner_only_web_and_api_routes(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);
        $draft = $this->createDraft($owner, $brand);

        $this->get("/brands/{$brand->id}")->assertRedirect('/login');
        $this->getJson("/api/v1/brands/{$brand->id}")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$brand->id}/posts")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$brand->id}/posts/{$post->id}")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$brand->id}/content-drafts")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$brand->id}/content-drafts/{$draft->id}")->assertUnauthorized();
    }

    public function test_brand_posts_and_content_drafts_cannot_cross_tenant_boundaries(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $brandA = Brand::factory()->create(['user_id' => $owner->id]);
        $brandB = Brand::factory()->create(['user_id' => $owner->id]);
        $foreignBrand = Brand::factory()->create(['user_id' => $otherUser->id]);

        $postB = $this->createPost($owner, $brandB);
        $draftB = $this->createDraft($owner, $brandB);
        $foreignPost = $this->createPost($otherUser, $foreignBrand);
        $foreignDraft = $this->createDraft($otherUser, $foreignBrand);

        // Same owner cannot access Brand B post/draft via Brand A route
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/posts/{$postB->id}")
            ->assertForbidden();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/content-drafts/{$draftB->id}")
            ->assertForbidden();

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brandA->id}/content-drafts/{$draftB->id}", [
                'title' => 'Tampered Cross-Brand Title',
                'prompt' => 'Tampered prompt',
                'body' => 'Tampered body',
            ])
            ->assertForbidden();

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/brands/{$brandA->id}/content-drafts/{$draftB->id}")
            ->assertForbidden();

        // Owner cannot access foreign user's post/draft via own brand route
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/posts/{$foreignPost->id}")
            ->assertForbidden();

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/content-drafts/{$foreignDraft->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('brand_content_drafts', [
            'id' => $draftB->id,
            'brand_id' => $brandB->id,
            'title' => 'Synthetic Owner-Only Draft',
        ]);
        $this->assertDatabaseHas('brand_content_drafts', [
            'id' => $foreignDraft->id,
            'brand_id' => $foreignBrand->id,
        ]);
    }
}
