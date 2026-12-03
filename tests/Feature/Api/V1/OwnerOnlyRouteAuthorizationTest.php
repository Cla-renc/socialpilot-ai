<?php

namespace Tests\Feature\Api\V1;

use App\Models\Brand;
use App\Models\BrandApprovalRequest;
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
            'content' => 'Synthetic authorization regression test post.',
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

    private function createMember(Brand $brand, User $owner, string $role, string $status = 'active'): User
    {
        $memberUser = User::factory()->create();

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $memberUser->id,
            'role' => $role,
            'status' => $status,
            'invited_by' => $owner->id,
        ]);

        return $memberUser;
    }

    public function test_brand_owner_and_active_members_can_access_permitted_read_routes(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id, 'name' => 'Shared Alpha Brand']);
        $post = $this->createPost($owner, $brand);
        $draft = $this->createDraft($owner, $brand);

        $actors = ['owner' => $owner];
        foreach (['admin', 'editor', 'reviewer', 'viewer'] as $role) {
            $actors[$role] = $this->createMember($brand, $owner, $role, 'active');
        }

        foreach ($actors as $actor) {
            $this->actingAs($actor)
                ->get('/brands')
                ->assertOk()
                ->assertSee($brand->name);

            $this->actingAs($actor)
                ->get("/brands/{$brand->id}")
                ->assertOk();

            $this->actingAs($actor, 'sanctum')
                ->getJson('/api/v1/brands')
                ->assertOk()
                ->assertJsonPath('data.0.id', $brand->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $brand->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/overview")
                ->assertOk()
                ->assertJsonPath('data.brand_id', $brand->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/posts")
                ->assertOk()
                ->assertJsonPath('data.0.id', $post->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/posts/{$post->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $post->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/content-drafts")
                ->assertOk()
                ->assertJsonPath('data.0.id', $draft->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/content-drafts/{$draft->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $draft->id);
        }
    }

    public function test_inactive_members_and_unrelated_users_are_denied_brand_read_routes(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);
        $draft = $this->createDraft($owner, $brand);

        $actors = [
            'pending' => $this->createMember($brand, $owner, 'admin', 'pending'),
            'suspended' => $this->createMember($brand, $owner, 'editor', 'suspended'),
            'revoked' => $this->createMember($brand, $owner, 'viewer', 'revoked'),
            'unrelated' => User::factory()->create(),
        ];

        foreach ($actors as $actor) {
            $this->actingAs($actor)
                ->get("/brands/{$brand->id}")
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}")
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}/overview")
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

    public function test_brand_listings_do_not_expose_unrelated_or_inactive_tenant_brands(): void
    {
        $user = User::factory()->create();
        $otherOwner = User::factory()->create();

        $ownedBrand = Brand::factory()->create(['user_id' => $user->id, 'name' => 'TenantOwnedAlpha']);
        $activeMemberBrand = Brand::factory()->create(['user_id' => $otherOwner->id, 'name' => 'TenantSharedBeta']);
        $pendingBrand = Brand::factory()->create(['user_id' => $otherOwner->id, 'name' => 'TenantPendingGamma']);
        $suspendedBrand = Brand::factory()->create(['user_id' => $otherOwner->id, 'name' => 'TenantSuspendedDelta']);
        $revokedBrand = Brand::factory()->create(['user_id' => $otherOwner->id, 'name' => 'TenantRevokedEpsilon']);
        $unrelatedBrand = Brand::factory()->create(['user_id' => $otherOwner->id, 'name' => 'TenantUnrelatedZeta']);

        BrandMember::create([
            'brand_id' => $activeMemberBrand->id,
            'user_id' => $user->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $otherOwner->id,
        ]);
        BrandMember::create([
            'brand_id' => $pendingBrand->id,
            'user_id' => $user->id,
            'role' => 'admin',
            'status' => 'pending',
            'invited_by' => $otherOwner->id,
        ]);
        BrandMember::create([
            'brand_id' => $suspendedBrand->id,
            'user_id' => $user->id,
            'role' => 'editor',
            'status' => 'suspended',
            'invited_by' => $otherOwner->id,
        ]);
        BrandMember::create([
            'brand_id' => $revokedBrand->id,
            'user_id' => $user->id,
            'role' => 'reviewer',
            'status' => 'revoked',
            'invited_by' => $otherOwner->id,
        ]);

        $webResponse = $this->actingAs($user)
            ->get('/brands?search=Tenant')
            ->assertOk();

        $webResponse->assertSee($ownedBrand->name)
            ->assertSee($activeMemberBrand->name)
            ->assertDontSee($pendingBrand->name)
            ->assertDontSee($suspendedBrand->name)
            ->assertDontSee($revokedBrand->name)
            ->assertDontSee($unrelatedBrand->name);

        $apiResponse = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/brands?search=Tenant')
            ->assertOk();

        $returnedIds = collect($apiResponse->json('data'))->pluck('id')->all();

        $this->assertContains($ownedBrand->id, $returnedIds);
        $this->assertContains($activeMemberBrand->id, $returnedIds);
        $this->assertNotContains($pendingBrand->id, $returnedIds);
        $this->assertNotContains($suspendedBrand->id, $returnedIds);
        $this->assertNotContains($revokedBrand->id, $returnedIds);
        $this->assertNotContains($unrelatedBrand->id, $returnedIds);
    }

    public function test_active_members_remain_denied_owner_only_settings_edit_delete_and_write_routes(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $draft = $this->createDraft($owner, $brand);

        $this->actingAs($owner)->get("/brands/{$brand->id}/edit")->assertOk();
        $this->actingAs($owner)->get("/brands/{$brand->id}/settings")->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson("/api/v1/brands/{$brand->id}/settings")->assertOk();
        $this->actingAs($owner, 'sanctum')
            ->patchJson("/api/v1/brands/{$brand->id}/status", ['status' => 'paused'])
            ->assertOk();
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/activate")
            ->assertOk();

        $nonOwners = ['unrelated' => User::factory()->create()];
        foreach (['admin', 'editor', 'reviewer', 'viewer'] as $role) {
            $nonOwners[$role] = $this->createMember($brand, $owner, $role, 'active');
        }

        foreach ($nonOwners as $actor) {
            $this->actingAs($actor)->get("/brands/{$brand->id}/edit")->assertForbidden();
            $this->actingAs($actor)->get("/brands/{$brand->id}/settings")->assertForbidden();
            $this->actingAs($actor)->put("/brands/{$brand->id}", ['name' => 'Tampered'])->assertForbidden();
            $this->actingAs($actor)->put("/brands/{$brand->id}/settings", ['name' => 'Tampered'])->assertForbidden();
            $this->actingAs($actor)->delete("/brands/{$brand->id}")->assertForbidden();

            $this->actingAs($actor, 'sanctum')->getJson("/api/v1/brands/{$brand->id}/settings")->assertForbidden();
            $this->actingAs($actor, 'sanctum')->putJson("/api/v1/brands/{$brand->id}", ['name' => 'Tampered'])->assertForbidden();
            $this->actingAs($actor, 'sanctum')->putJson("/api/v1/brands/{$brand->id}/settings", ['name' => 'Tampered'])->assertForbidden();
            $this->actingAs($actor, 'sanctum')->patchJson("/api/v1/brands/{$brand->id}/status", ['status' => 'paused'])->assertForbidden();
            $this->actingAs($actor, 'sanctum')->postJson("/api/v1/brands/{$brand->id}/activate")->assertForbidden();
            $this->actingAs($actor, 'sanctum')->deleteJson("/api/v1/brands/{$brand->id}")->assertForbidden();

            $this->actingAs($actor, 'sanctum')->postJson("/api/v1/brands/{$brand->id}/posts", [
                'provider' => 'internal',
                'platform' => 'linkedin',
                'content' => 'Unauthorized write',
            ])->assertForbidden();

            $this->actingAs($actor, 'sanctum')->postJson("/api/v1/brands/{$brand->id}/content-drafts", [
                'title' => 'Unauthorized draft',
                'prompt' => 'Unauthorized prompt',
                'body' => 'Unauthorized body',
            ])->assertForbidden();

            $this->actingAs($actor, 'sanctum')->putJson("/api/v1/brands/{$brand->id}/content-drafts/{$draft->id}", [
                'title' => 'Unauthorized update',
                'prompt' => 'Unauthorized prompt',
                'body' => 'Unauthorized body',
            ])->assertForbidden();

            $this->actingAs($actor, 'sanctum')->deleteJson("/api/v1/brands/{$brand->id}/content-drafts/{$draft->id}")->assertForbidden();
        }
    }

    public function test_active_members_do_not_gain_approval_authority_through_read_access(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);

        $editor = $this->createMember($brand, $owner, 'editor', 'active');
        $reviewer = $this->createMember($brand, $owner, 'reviewer', 'active');
        $viewer = $this->createMember($brand, $owner, 'viewer', 'active');

        $approval = BrandApprovalRequest::create([
            'brand_id' => $brand->id,
            'requested_by' => $editor->id,
            'resource_type' => 'brand_post',
            'resource_id' => $post->id,
            'status' => 'pending',
        ]);

        // Viewer and editor can read the brand and post, but cannot approve/reject
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$brand->id}/posts/{$post->id}")->assertOk();
        $this->actingAs($editor, 'sanctum')->getJson("/api/v1/brands/{$brand->id}/posts/{$post->id}")->assertOk();

        $this->actingAs($viewer, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", ['status' => 'approved'])
            ->assertForbidden();

        $this->actingAs($editor, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", ['status' => 'approved'])
            ->assertForbidden();

        // Viewer and reviewer can read the brand, but cannot request approval
        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_post',
                'resource_id' => $post->id,
            ])
            ->assertForbidden();

        $this->actingAs($reviewer, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_post',
                'resource_id' => $post->id,
            ])
            ->assertForbidden();
    }

    public function test_unauthenticated_visitor_is_denied_on_web_and_api_brand_routes(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);
        $draft = $this->createDraft($owner, $brand);

        $this->get('/brands')->assertRedirect('/login');
        $this->get("/brands/{$brand->id}")->assertRedirect('/login');
        $this->get("/brands/{$brand->id}/edit")->assertRedirect('/login');
        $this->get("/brands/{$brand->id}/settings")->assertRedirect('/login');

        $this->getJson('/api/v1/brands')->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$brand->id}")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$brand->id}/overview")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$brand->id}/settings")->assertUnauthorized();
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

        $activeMemberAOnly = $this->createMember($brandA, $owner, 'viewer', 'active');
        $activeMemberBothAB = $this->createMember($brandA, $owner, 'viewer', 'active');
        BrandMember::create([
            'brand_id' => $brandB->id,
            'user_id' => $activeMemberBothAB->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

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

        // Active member of Brand A cannot access Brand B or foreign brand post/draft via Brand A route
        $this->actingAs($activeMemberAOnly, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/posts/{$postB->id}")
            ->assertForbidden();

        $this->actingAs($activeMemberAOnly, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/content-drafts/{$draftB->id}")
            ->assertForbidden();

        $this->actingAs($activeMemberAOnly, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/posts/{$foreignPost->id}")
            ->assertForbidden();

        $this->actingAs($activeMemberAOnly, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/content-drafts/{$foreignDraft->id}")
            ->assertForbidden();

        // Active member of BOTH Brand A and Brand B cannot access Brand B post/draft via Brand A route
        $this->actingAs($activeMemberBothAB, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/posts/{$postB->id}")
            ->assertForbidden();

        $this->actingAs($activeMemberBothAB, 'sanctum')
            ->getJson("/api/v1/brands/{$brandA->id}/content-drafts/{$draftB->id}")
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

    public function test_brand_permission_contract_matches_owner_only_and_role_route_authorization(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        $admin = $this->createMember($brand, $owner, 'admin', 'active');
        $editor = $this->createMember($brand, $owner, 'editor', 'active');
        $reviewer = $this->createMember($brand, $owner, 'reviewer', 'active');
        $viewer = $this->createMember($brand, $owner, 'viewer', 'active');

        $ownerData = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}")
            ->assertOk()
            ->json('data');

        $this->assertSame('owner', $ownerData['current_user_role']);
        $this->assertNull($ownerData['current_user_membership_status']);
        $this->assertTrue($ownerData['permissions']['edit_brand']);
        $this->assertTrue($ownerData['permissions']['manage_brand_settings']);
        $this->assertTrue($ownerData['permissions']['delete_brand']);
        $this->assertTrue($ownerData['permissions']['create_posts']);
        $this->assertTrue($ownerData['permissions']['create_content_drafts']);

        foreach ([
            ['user' => $admin, 'role' => 'admin', 'manage_members' => true, 'request_approval' => true, 'approve_content' => true],
            ['user' => $editor, 'role' => 'editor', 'manage_members' => false, 'request_approval' => true, 'approve_content' => false],
            ['user' => $reviewer, 'role' => 'reviewer', 'manage_members' => false, 'request_approval' => false, 'approve_content' => true],
            ['user' => $viewer, 'role' => 'viewer', 'manage_members' => false, 'request_approval' => false, 'approve_content' => false],
        ] as $case) {
            $data = $this->actingAs($case['user'], 'sanctum')
                ->getJson("/api/v1/brands/{$brand->id}")
                ->assertOk()
                ->json('data');

            $this->assertSame($case['role'], $data['current_user_role']);
            $this->assertSame('active', $data['current_user_membership_status']);
            $this->assertFalse($data['permissions']['edit_brand']);
            $this->assertFalse($data['permissions']['manage_brand_settings']);
            $this->assertFalse($data['permissions']['delete_brand']);
            $this->assertFalse($data['permissions']['create_posts']);
            $this->assertFalse($data['permissions']['create_content_drafts']);
            $this->assertFalse($data['permissions']['edit_content_drafts']);
            $this->assertFalse($data['permissions']['delete_content_drafts']);
            $this->assertSame($case['manage_members'], $data['permissions']['manage_brand_members']);
            $this->assertSame($case['request_approval'], $data['permissions']['request_approval']);
            $this->assertSame($case['approve_content'], $data['permissions']['approve_content']);
        }
    }
}
