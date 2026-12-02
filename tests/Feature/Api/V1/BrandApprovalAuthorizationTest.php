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

class BrandApprovalAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createPost(User $user, Brand $brand): BrandPost
    {
        return BrandPost::create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'provider' => 'internal',
            'platform' => 'linkedin',
            'status' => 'queued',
            'content' => 'Approval test post content.',
        ]);
    }

    private function createDraft(User $user, Brand $brand): BrandContentDraft
    {
        return BrandContentDraft::create([
            'user_id' => $user->id,
            'brand_id' => $brand->id,
            'title' => 'Approval Test Draft',
            'prompt' => 'Draft prompt',
            'body' => 'Approval test draft body.',
            'status' => 'draft',
        ]);
    }

    public function test_brand_owner_can_create_approve_and_reject_approval_requests(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);

        $createResponse = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_post',
                'resource_id' => $post->id,
                'notes' => 'Ready for review',
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.brand_id', $brand->id)
            ->assertJsonPath('data.resource_type', 'brand_post')
            ->assertJsonPath('data.resource_id', $post->id)
            ->assertJsonPath('data.status', 'pending');

        $approvalId = $createResponse->json('data.id');

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approvalId}", [
                'status' => 'approved',
                'notes' => 'Approved by owner',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', $owner->id);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approvalId}", [
                'status' => 'rejected',
                'notes' => 'Needs revision',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.approved_by', $owner->id);
    }

    public function test_active_brand_admin_and_reviewer_can_approve_and_reject(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $reviewer = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $draft = $this->createDraft($owner, $brand);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $admin->id,
            'role' => 'admin',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $reviewer->id,
            'role' => 'reviewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $approval = BrandApprovalRequest::create([
            'brand_id' => $brand->id,
            'requested_by' => $owner->id,
            'resource_type' => 'brand_content_draft',
            'resource_id' => $draft->id,
            'status' => 'pending',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
                'status' => 'approved',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', $admin->id);

        $this->actingAs($reviewer, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
                'status' => 'rejected',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.approved_by', $reviewer->id);
    }

    public function test_editor_can_request_pending_approval_but_cannot_approve_or_reject(): void
    {
        $owner = User::factory()->create();
        $editor = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $draft = $this->createDraft($owner, $brand);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $editor->id,
            'role' => 'editor',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $createResponse = $this->actingAs($editor, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_content_draft',
                'resource_id' => $draft->id,
                'notes' => 'Please review this draft',
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $approvalId = $createResponse->json('data.id');

        // Editor cannot self-approve on creation
        $this->actingAs($editor, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_content_draft',
                'resource_id' => $draft->id,
                'status' => 'approved',
            ])
            ->assertForbidden();

        // Editor cannot approve or reject an existing request
        $this->actingAs($editor, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approvalId}", [
                'status' => 'approved',
            ])
            ->assertForbidden();

        $this->actingAs($editor, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approvalId}", [
                'status' => 'rejected',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('brand_approval_requests', [
            'id' => $approvalId,
            'status' => 'pending',
            'approved_by' => null,
        ]);
        $this->assertDatabaseCount('brand_approval_requests', 1);
    }

    public function test_viewer_pending_member_unrelated_user_and_guest_are_denied(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $pendingAdmin = User::factory()->create();
        $unrelated = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $viewer->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $pendingAdmin->id,
            'role' => 'admin',
            'status' => 'pending',
            'invited_by' => $owner->id,
        ]);

        $approval = BrandApprovalRequest::create([
            'brand_id' => $brand->id,
            'requested_by' => $owner->id,
            'resource_type' => 'brand_post',
            'resource_id' => $post->id,
            'status' => 'pending',
        ]);

        foreach ([$viewer, $pendingAdmin, $unrelated] as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                    'resource_type' => 'brand_post',
                    'resource_id' => $post->id,
                ])
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
                    'status' => 'approved',
                ])
                ->assertForbidden();

            $this->actingAs($actor, 'sanctum')
                ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
                    'status' => 'rejected',
                ])
                ->assertForbidden();
        }

        // Unrelated user also denied on index
        $this->actingAs($unrelated, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}/approval-requests")
            ->assertForbidden();

        $this->assertDatabaseHas('brand_approval_requests', [
            'id' => $approval->id,
            'status' => 'pending',
            'approved_by' => null,
        ]);
        $this->assertDatabaseCount('brand_approval_requests', 1);
    }

    public function test_unauthenticated_visitor_is_denied_on_all_approval_endpoints(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $post = $this->createPost($owner, $brand);
        $approval = BrandApprovalRequest::create([
            'brand_id' => $brand->id,
            'requested_by' => $owner->id,
            'resource_type' => 'brand_post',
            'resource_id' => $post->id,
            'status' => 'pending',
        ]);

        $this->getJson("/api/v1/brands/{$brand->id}/approval-requests")->assertUnauthorized();
        $this->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
            'resource_type' => 'brand_post',
            'resource_id' => $post->id,
        ])->assertUnauthorized();
        $this->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
            'status' => 'approved',
        ])->assertUnauthorized();

        $this->assertDatabaseHas('brand_approval_requests', [
            'id' => $approval->id,
            'status' => 'pending',
            'approved_by' => null,
        ]);
        $this->assertDatabaseCount('brand_approval_requests', 1);
    }

    public function test_resource_ownership_validation_blocks_cross_brand_missing_and_invalid_resources(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $otherOwnedBrand = Brand::factory()->create(['user_id' => $owner->id]);
        $foreignBrand = Brand::factory()->create(['user_id' => $otherUser->id]);

        $otherOwnedPost = $this->createPost($owner, $otherOwnedBrand);
        $foreignDraft = $this->createDraft($otherUser, $foreignBrand);

        // 1. Same owner, different brand post
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_post',
                'resource_id' => $otherOwnedPost->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_id']);

        // 2. Foreign user, different brand draft (even with tampered brand_id in payload)
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'brand_id' => $foreignBrand->id,
                'resource_type' => 'brand_content_draft',
                'resource_id' => $foreignDraft->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_id']);

        // 3. Nonexistent resource ID
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_post',
                'resource_id' => 999999,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_id']);

        // 4. Missing resource_id
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'brand_post',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_id']);

        // 5. Unsupported resource_type
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/approval-requests", [
                'resource_type' => 'user',
                'resource_id' => $owner->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_type']);

        $this->assertDatabaseCount('brand_approval_requests', 0);

        // 6. Cross-brand approval request update blocked
        $foreignApproval = BrandApprovalRequest::create([
            'brand_id' => $foreignBrand->id,
            'requested_by' => $otherUser->id,
            'resource_type' => 'brand_content_draft',
            'resource_id' => $foreignDraft->id,
            'status' => 'pending',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$foreignApproval->id}", [
                'status' => 'approved',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('brand_approval_requests', [
            'id' => $foreignApproval->id,
            'brand_id' => $foreignBrand->id,
            'status' => 'pending',
            'approved_by' => null,
        ]);
    }
}
