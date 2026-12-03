<?php

namespace Tests\Feature\Api\V1;

use App\Models\Brand;
use App\Models\BrandApprovalRequest;
use App\Models\BrandContentDraft;
use App\Models\BrandMember;
use App\Models\BrandPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RoleBasedBrandReadAccessFixtureTest extends TestCase
{
    use RefreshDatabase;

    private function buildSyntheticFixture(): array
    {
        $owner = User::factory()->create([
            'name' => 'sp_test_5811_owner',
            'email' => 'sp_test_5811_owner@example.invalid',
        ]);
        $unrelated = User::factory()->create([
            'name' => 'sp_test_5811_unrelated',
            'email' => 'sp_test_5811_unrelated@example.invalid',
        ]);

        $brandA = Brand::factory()->create([
            'user_id' => $owner->id,
            'name' => 'SP_TEST_5811_BRAND_ALPHA',
            'status' => 'active',
        ]);
        $brandB = Brand::factory()->create([
            'user_id' => $unrelated->id,
            'name' => 'SP_TEST_5811_BRAND_BETA',
            'status' => 'active',
        ]);

        $members = [];
        $roleSpecs = [
            'admin' => ['role' => 'admin', 'status' => 'active'],
            'editor' => ['role' => 'editor', 'status' => 'active'],
            'reviewer' => ['role' => 'reviewer', 'status' => 'active'],
            'viewer' => ['role' => 'viewer', 'status' => 'active'],
            'pending' => ['role' => 'viewer', 'status' => 'pending'],
            'suspended' => ['role' => 'editor', 'status' => 'suspended'],
            'revoked' => ['role' => 'admin', 'status' => 'revoked'],
        ];

        foreach ($roleSpecs as $key => $spec) {
            $user = User::factory()->create([
                'name' => "sp_test_5811_{$key}",
                'email' => "sp_test_5811_{$key}@example.invalid",
            ]);
            BrandMember::create([
                'brand_id' => $brandA->id,
                'user_id' => $user->id,
                'role' => $spec['role'],
                'status' => $spec['status'],
                'invited_by' => $owner->id,
            ]);
            $members[$key] = $user;
        }

        $postA = BrandPost::create([
            'user_id' => $owner->id,
            'brand_id' => $brandA->id,
            'provider' => 'internal',
            'platform' => 'linkedin',
            'status' => 'queued',
            'content' => 'sp_test_5811_post_alpha',
        ]);
        $postB = BrandPost::create([
            'user_id' => $unrelated->id,
            'brand_id' => $brandB->id,
            'provider' => 'internal',
            'platform' => 'linkedin',
            'status' => 'queued',
            'content' => 'sp_test_5811_post_beta',
        ]);

        $draftA = BrandContentDraft::create([
            'user_id' => $owner->id,
            'brand_id' => $brandA->id,
            'title' => 'sp_test_5811_draft_alpha',
            'prompt' => 'sp_test_5811_prompt_alpha',
            'body' => 'sp_test_5811_body_alpha',
            'status' => 'draft',
        ]);
        $draftB = BrandContentDraft::create([
            'user_id' => $unrelated->id,
            'brand_id' => $brandB->id,
            'title' => 'sp_test_5811_draft_beta',
            'prompt' => 'sp_test_5811_prompt_beta',
            'body' => 'sp_test_5811_body_beta',
            'status' => 'draft',
        ]);

        return compact('owner', 'unrelated', 'brandA', 'brandB', 'members', 'postA', 'postB', 'draftA', 'draftB');
    }

    public function test_sqlite_memory_isolation_and_clean_initial_state(): void
    {
        $this->assertSame('sqlite', DB::getDefaultConnection());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->assertSame(0, User::count());
        $this->assertSame(0, Brand::count());
        $this->assertSame(0, BrandMember::count());
        $this->assertSame(0, BrandPost::count());
        $this->assertSame(0, BrandContentDraft::count());

        $this->buildSyntheticFixture();

        $this->assertSame(9, User::count());
        $this->assertSame(2, Brand::count());
        $this->assertSame(7, BrandMember::count());
        $this->assertSame(2, BrandPost::count());
        $this->assertSame(2, BrandContentDraft::count());
    }

    public function test_owner_and_active_members_can_read_authorized_brand_and_resources(): void
    {
        $fx = $this->buildSyntheticFixture();
        $actors = [
            'owner' => $fx['owner'],
            'admin' => $fx['members']['admin'],
            'editor' => $fx['members']['editor'],
            'reviewer' => $fx['members']['reviewer'],
            'viewer' => $fx['members']['viewer'],
        ];

        foreach ($actors as $actor) {
            $this->actingAs($actor)
                ->get('/brands')
                ->assertOk()
                ->assertSee($fx['brandA']->name)
                ->assertDontSee($fx['brandB']->name);

            $this->actingAs($actor)
                ->get("/brands/{$fx['brandA']->id}")
                ->assertOk();

            $this->actingAs($actor, 'sanctum')
                ->getJson('/api/v1/brands')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $fx['brandA']->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $fx['brandA']->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}/overview")
                ->assertOk()
                ->assertJsonPath('data.brand_id', $fx['brandA']->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}/posts")
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $fx['postA']->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}/posts/{$fx['postA']->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $fx['postA']->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts")
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $fx['draftA']->id);

            $this->actingAs($actor, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts/{$fx['draftA']->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $fx['draftA']->id);
        }
    }

    public function test_inactive_members_unrelated_user_and_unauthenticated_visitors_are_denied(): void
    {
        $fx = $this->buildSyntheticFixture();

        $this->get('/brands')->assertRedirect('/login');
        $this->get("/brands/{$fx['brandA']->id}")->assertRedirect('/login');

        $this->getJson('/api/v1/brands')->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$fx['brandA']->id}")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$fx['brandA']->id}/overview")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$fx['brandA']->id}/posts")->assertUnauthorized();
        $this->getJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts")->assertUnauthorized();

        $deniedActors = [
            $fx['members']['pending'],
            $fx['members']['suspended'],
            $fx['members']['revoked'],
            $fx['unrelated'],
        ];

        foreach ($deniedActors as $actor) {
            $this->actingAs($actor)
                ->get("/brands/{$fx['brandA']->id}")
                ->assertForbidden();

            $list = $this->actingAs($actor, 'sanctum')
                ->getJson('/api/v1/brands')
                ->assertOk();
            $this->assertNotContains($fx['brandA']->id, collect($list->json('data'))->pluck('id')->all());

            $this->actingAs($actor, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}")->assertForbidden();
            $this->actingAs($actor, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/overview")->assertForbidden();
            $this->actingAs($actor, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/posts")->assertForbidden();
            $this->actingAs($actor, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/posts/{$fx['postA']->id}")->assertForbidden();
            $this->actingAs($actor, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts")->assertForbidden();
            $this->actingAs($actor, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts/{$fx['draftA']->id}")->assertForbidden();
        }
    }

    public function test_cross_brand_resource_substitution_and_listing_filtering_isolation(): void
    {
        $fx = $this->buildSyntheticFixture();
        $viewer = $fx['members']['viewer'];

        // Single-brand member cannot read Brand B or substitute Brand B resources under Brand A
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandB']->id}")->assertForbidden();
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/posts/{$fx['postB']->id}")->assertForbidden();
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts/{$fx['draftB']->id}")->assertForbidden();

        // Pagination and search filtering must not leak Brand B
        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/brands?search=SP_TEST_5811&status=active&per_page=1&page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $fx['brandA']->id);

        // Dual-brand active member still cannot cross-substitute resources across Brand A and Brand B
        BrandMember::create([
            'brand_id' => $fx['brandB']->id,
            'user_id' => $viewer->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $fx['unrelated']->id,
        ]);

        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandB']->id}/posts/{$fx['postB']->id}")->assertOk();
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/posts/{$fx['postB']->id}")->assertForbidden();
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts/{$fx['draftB']->id}")->assertForbidden();
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandB']->id}/posts/{$fx['postA']->id}")->assertForbidden();
        $this->actingAs($viewer, 'sanctum')->getJson("/api/v1/brands/{$fx['brandB']->id}/content-drafts/{$fx['draftA']->id}")->assertForbidden();
    }

    public function test_owner_only_operations_remain_restricted_for_all_non_owners(): void
    {
        $fx = $this->buildSyntheticFixture();

        $this->actingAs($fx['owner'])->get("/brands/{$fx['brandA']->id}/edit")->assertOk();
        $this->actingAs($fx['owner'])->get("/brands/{$fx['brandA']->id}/settings")->assertOk();
        $this->actingAs($fx['owner'], 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/settings")->assertOk();

        foreach ($fx['members'] as $nonOwner) {
            $this->actingAs($nonOwner)->get("/brands/{$fx['brandA']->id}/edit")->assertForbidden();
            $this->actingAs($nonOwner)->get("/brands/{$fx['brandA']->id}/settings")->assertForbidden();
            $this->actingAs($nonOwner)->put("/brands/{$fx['brandA']->id}/settings", ['name' => 'Blocked'])->assertForbidden();
            $this->actingAs($nonOwner)->put("/brands/{$fx['brandA']->id}", ['name' => 'Blocked'])->assertForbidden();
            $this->actingAs($nonOwner)->delete("/brands/{$fx['brandA']->id}")->assertForbidden();
            $this->actingAs($nonOwner)->get("/brands/{$fx['brandA']->id}/content")->assertForbidden();
            $this->actingAs($nonOwner)->get("/brands/{$fx['brandA']->id}/content/{$fx['draftA']->id}")->assertForbidden();

            $this->actingAs($nonOwner, 'sanctum')->getJson("/api/v1/brands/{$fx['brandA']->id}/settings")->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->putJson("/api/v1/brands/{$fx['brandA']->id}/settings", ['name' => 'Blocked'])->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->putJson("/api/v1/brands/{$fx['brandA']->id}", ['name' => 'Blocked'])->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->patchJson("/api/v1/brands/{$fx['brandA']->id}/status", ['status' => 'paused'])->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->postJson("/api/v1/brands/{$fx['brandA']->id}/activate")->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->deleteJson("/api/v1/brands/{$fx['brandA']->id}")->assertForbidden();

            $this->actingAs($nonOwner, 'sanctum')->postJson("/api/v1/brands/{$fx['brandA']->id}/posts", [
                'provider' => 'internal',
                'platform' => 'linkedin',
                'content' => 'Blocked write',
            ])->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->postJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts", [
                'title' => 'Blocked',
                'prompt' => 'Blocked write prompt payload',
                'body' => 'Blocked',
            ])->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->putJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts/{$fx['draftA']->id}", [
                'title' => 'Blocked',
                'prompt' => 'Blocked write prompt payload',
                'body' => 'Blocked',
            ])->assertForbidden();
            $this->actingAs($nonOwner, 'sanctum')->deleteJson("/api/v1/brands/{$fx['brandA']->id}/content-drafts/{$fx['draftA']->id}")->assertForbidden();
        }
    }

    public function test_approval_boundaries_and_cross_brand_approval_isolation(): void
    {
        $fx = $this->buildSyntheticFixture();

        // Request approval: owner, admin, editor allowed; reviewer, viewer, inactive, unrelated denied
        foreach ([$fx['owner'], $fx['members']['admin'], $fx['members']['editor']] as $requester) {
            $this->actingAs($requester, 'sanctum')
                ->postJson("/api/v1/brands/{$fx['brandA']->id}/approval-requests", [
                    'resource_type' => 'brand_content_draft',
                    'resource_id' => $fx['draftA']->id,
                    'notes' => 'sp_test_5811 approval request',
                ])
                ->assertCreated();
        }

        foreach ([$fx['members']['reviewer'], $fx['members']['viewer'], $fx['members']['pending'], $fx['members']['suspended'], $fx['members']['revoked'], $fx['unrelated']] as $nonRequester) {
            $this->actingAs($nonRequester, 'sanctum')
                ->postJson("/api/v1/brands/{$fx['brandA']->id}/approval-requests", [
                    'resource_type' => 'brand_content_draft',
                    'resource_id' => $fx['draftA']->id,
                ])
                ->assertForbidden();
        }

        $approvalA = BrandApprovalRequest::create([
            'brand_id' => $fx['brandA']->id,
            'requested_by' => $fx['members']['editor']->id,
            'resource_type' => 'brand_content_draft',
            'resource_id' => $fx['draftA']->id,
            'status' => 'pending',
        ]);
        $approvalB = BrandApprovalRequest::create([
            'brand_id' => $fx['brandB']->id,
            'requested_by' => $fx['unrelated']->id,
            'resource_type' => 'brand_content_draft',
            'resource_id' => $fx['draftB']->id,
            'status' => 'pending',
        ]);

        // Approve: owner, admin, reviewer allowed; editor, viewer, inactive, unrelated denied
        foreach ([$fx['owner'], $fx['members']['admin'], $fx['members']['reviewer']] as $approver) {
            $this->actingAs($approver, 'sanctum')
                ->putJson("/api/v1/brands/{$fx['brandA']->id}/approval-requests/{$approvalA->id}", [
                    'status' => 'approved',
                ])
                ->assertOk();
        }

        foreach ([$fx['members']['editor'], $fx['members']['viewer'], $fx['members']['pending'], $fx['members']['suspended'], $fx['members']['revoked'], $fx['unrelated']] as $nonApprover) {
            $this->actingAs($nonApprover, 'sanctum')
                ->putJson("/api/v1/brands/{$fx['brandA']->id}/approval-requests/{$approvalA->id}", [
                    'status' => 'approved',
                ])
                ->assertForbidden();
        }

        // Cross-brand approval substitution denied even for owner of Brand A
        $this->actingAs($fx['owner'], 'sanctum')
            ->putJson("/api/v1/brands/{$fx['brandA']->id}/approval-requests/{$approvalB->id}", [
                'status' => 'approved',
            ])
            ->assertForbidden();
    }
}
