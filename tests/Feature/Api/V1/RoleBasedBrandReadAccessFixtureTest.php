<?php

namespace Tests\Feature\Api\V1;

use App\Http\Resources\Api\V1\BrandResource;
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

    /**
     * @return array<int, string>
     */
    private function expectedPermissionKeys(): array
    {
        return [
            'view_brand',
            'edit_brand',
            'manage_brand_settings',
            'delete_brand',
            'manage_brand_members',
            'view_posts',
            'create_posts',
            'view_content_drafts',
            'create_content_drafts',
            'edit_content_drafts',
            'delete_content_drafts',
            'request_approval',
            'approve_content',
        ];
    }

    /**
     * @param  array<string, mixed>  $permissions
     */
    private function assertExactPermissionMap(array $permissions, array $expectedTrueKeys): void
    {
        $expectedKeys = $this->expectedPermissionKeys();
        $this->assertSame($expectedKeys, array_keys($permissions));
        $this->assertArrayNotHasKey('edit_posts', $permissions);
        $this->assertArrayNotHasKey('delete_posts', $permissions);

        foreach ($expectedKeys as $key) {
            $this->assertIsBool($permissions[$key]);
            $this->assertSame(
                in_array($key, $expectedTrueKeys, true),
                $permissions[$key],
                "Unexpected boolean value for permission [{$key}]."
            );
        }
    }

    public function test_caller_permission_contract_across_endpoints_and_backward_compatibility(): void
    {
        $fx = $this->buildSyntheticFixture();

        $expectedByActor = [
            'owner' => [
                'user' => $fx['owner'],
                'role' => 'owner',
                'status' => null,
                'true_keys' => $this->expectedPermissionKeys(),
            ],
            'admin' => [
                'user' => $fx['members']['admin'],
                'role' => 'admin',
                'status' => 'active',
                'true_keys' => [
                    'view_brand',
                    'manage_brand_members',
                    'view_posts',
                    'view_content_drafts',
                    'request_approval',
                    'approve_content',
                ],
            ],
            'editor' => [
                'user' => $fx['members']['editor'],
                'role' => 'editor',
                'status' => 'active',
                'true_keys' => [
                    'view_brand',
                    'view_posts',
                    'view_content_drafts',
                    'request_approval',
                ],
            ],
            'reviewer' => [
                'user' => $fx['members']['reviewer'],
                'role' => 'reviewer',
                'status' => 'active',
                'true_keys' => [
                    'view_brand',
                    'view_posts',
                    'view_content_drafts',
                    'approve_content',
                ],
            ],
            'viewer' => [
                'user' => $fx['members']['viewer'],
                'role' => 'viewer',
                'status' => 'active',
                'true_keys' => [
                    'view_brand',
                    'view_posts',
                    'view_content_drafts',
                ],
            ],
        ];

        foreach ($expectedByActor as $spec) {
            $user = $spec['user'];

            $indexResponse = $this->actingAs($user, 'sanctum')
                ->getJson('/api/v1/brands')
                ->assertOk()
                ->assertJsonCount(1, 'data');

            $indexBrand = $indexResponse->json('data.0');
            $this->assertSame($fx['brandA']->id, $indexBrand['id']);
            $this->assertSame($fx['owner']->id, $indexBrand['user_id']);
            $this->assertSame($fx['brandA']->name, $indexBrand['name']);
            $this->assertSame($fx['brandA']->status, $indexBrand['status']);
            $this->assertArrayHasKey('settings', $indexBrand);
            $this->assertArrayHasKey('created_at', $indexBrand);
            $this->assertArrayHasKey('updated_at', $indexBrand);
            $this->assertArrayNotHasKey('members', $indexBrand);

            $this->assertSame($spec['role'], $indexBrand['current_user_role']);
            $this->assertSame($spec['status'], $indexBrand['current_user_membership_status']);
            $this->assertExactPermissionMap($indexBrand['permissions'], $spec['true_keys']);

            $showResponse = $this->actingAs($user, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}")
                ->assertOk();
            $showBrand = $showResponse->json('data');
            $this->assertArrayNotHasKey('members', $showBrand);
            $this->assertSame($spec['role'], $showBrand['current_user_role']);
            $this->assertSame($spec['status'], $showBrand['current_user_membership_status']);
            $this->assertExactPermissionMap($showBrand['permissions'], $spec['true_keys']);

            $overviewResponse = $this->actingAs($user, 'sanctum')
                ->getJson("/api/v1/brands/{$fx['brandA']->id}/overview")
                ->assertOk();
            $overviewData = $overviewResponse->json('data');
            $this->assertSame($fx['brandA']->id, $overviewData['brand_id']);
            $this->assertSame($spec['role'], $overviewData['current_user_role']);
            $this->assertSame($spec['status'], $overviewData['current_user_membership_status']);
            $this->assertExactPermissionMap($overviewData['permissions'], $spec['true_keys']);
        }
    }

    public function test_role_resolution_fails_closed_for_inactive_unknown_missing_and_conflicting_states(): void
    {
        $fx = $this->buildSyntheticFixture();
        $brand = $fx['brandA']->fresh();

        // Owner with a stale downgrading membership row still resolves as owner.
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $fx['owner']->id,
            'role' => 'viewer',
            'status' => 'pending',
            'invited_by' => $fx['owner']->id,
        ]);
        $ownerAccess = BrandResource::resolveCallerAccess($brand->fresh(), $fx['owner']);
        $this->assertSame('owner', $ownerAccess['current_user_role']);
        $this->assertNull($ownerAccess['current_user_membership_status']);
        $this->assertExactPermissionMap($ownerAccess['permissions'], $this->expectedPermissionKeys());

        // Inactive memberships retain recognized role/status but fail closed on permissions.
        foreach ([
            ['user' => $fx['members']['pending'], 'role' => 'viewer', 'status' => 'pending'],
            ['user' => $fx['members']['suspended'], 'role' => 'editor', 'status' => 'suspended'],
            ['user' => $fx['members']['revoked'], 'role' => 'admin', 'status' => 'revoked'],
        ] as $case) {
            $access = BrandResource::resolveCallerAccess($brand->fresh(), $case['user']);
            $this->assertSame($case['role'], $access['current_user_role']);
            $this->assertSame($case['status'], $access['current_user_membership_status']);
            $this->assertExactPermissionMap($access['permissions'], []);
        }

        // Unrelated / missing membership and unauthenticated user.
        $unrelatedAccess = BrandResource::resolveCallerAccess($brand->fresh(), $fx['unrelated']);
        $this->assertNull($unrelatedAccess['current_user_role']);
        $this->assertNull($unrelatedAccess['current_user_membership_status']);
        $this->assertExactPermissionMap($unrelatedAccess['permissions'], []);

        $nullUserAccess = BrandResource::resolveCallerAccess($brand->fresh(), null);
        $this->assertNull($nullUserAccess['current_user_role']);
        $this->assertNull($nullUserAccess['current_user_membership_status']);
        $this->assertExactPermissionMap($nullUserAccess['permissions'], []);

        // Unknown role and unknown status fail closed.
        $unknownRoleUser = User::factory()->create([
            'name' => 'sp_test_5811_unknown_role',
            'email' => 'sp_test_5811_unknown_role@example.invalid',
        ]);
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $unknownRoleUser->id,
            'role' => 'superadmin',
            'status' => 'active',
            'invited_by' => $fx['owner']->id,
        ]);
        $unknownRoleAccess = BrandResource::resolveCallerAccess($brand->fresh(), $unknownRoleUser);
        $this->assertNull($unknownRoleAccess['current_user_role']);
        $this->assertSame('active', $unknownRoleAccess['current_user_membership_status']);
        $this->assertExactPermissionMap($unknownRoleAccess['permissions'], []);

        $unknownStatusUser = User::factory()->create([
            'name' => 'sp_test_5811_unknown_status',
            'email' => 'sp_test_5811_unknown_status@example.invalid',
        ]);
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $unknownStatusUser->id,
            'role' => 'editor',
            'status' => 'archived',
            'invited_by' => $fx['owner']->id,
        ]);
        $unknownStatusAccess = BrandResource::resolveCallerAccess($brand->fresh(), $unknownStatusUser);
        $this->assertNull($unknownStatusAccess['current_user_role']);
        $this->assertNull($unknownStatusAccess['current_user_membership_status']);
        $this->assertExactPermissionMap($unknownStatusAccess['permissions'], []);

        // Conflicting in-memory membership rows fail closed rather than picking an arbitrary or privileged row.
        $conflictUser = User::factory()->create([
            'name' => 'sp_test_5811_conflict',
            'email' => 'sp_test_5811_conflict@example.invalid',
        ]);
        $brandWithConflict = $brand->fresh();
        $brandWithConflict->setRelation('members', collect([
            new BrandMember(['brand_id' => $brand->id, 'user_id' => $conflictUser->id, 'role' => 'admin', 'status' => 'active']),
            new BrandMember(['brand_id' => $brand->id, 'user_id' => $conflictUser->id, 'role' => 'viewer', 'status' => 'suspended']),
        ]));
        $conflictAccess = BrandResource::resolveCallerAccess($brandWithConflict, $conflictUser);
        $this->assertNull($conflictAccess['current_user_role']);
        $this->assertNull($conflictAccess['current_user_membership_status']);
        $this->assertExactPermissionMap($conflictAccess['permissions'], []);
    }

    public function test_brand_listing_constrained_eager_loading_prevents_n_plus_one_queries(): void
    {
        $owner = User::factory()->create([
            'name' => 'sp_test_5811_perf_owner',
            'email' => 'sp_test_5811_perf_owner@example.invalid',
        ]);
        $member = User::factory()->create([
            'name' => 'sp_test_5811_perf_member',
            'email' => 'sp_test_5811_perf_member@example.invalid',
        ]);

        $brands = [];
        for ($i = 1; $i <= 5; $i++) {
            $brand = Brand::factory()->create([
                'user_id' => $owner->id,
                'name' => "SP_TEST_5811_PERF_{$i}",
                'status' => 'active',
            ]);
            BrandMember::create([
                'brand_id' => $brand->id,
                'user_id' => $member->id,
                'role' => 'editor',
                'status' => 'active',
                'invited_by' => $owner->id,
            ]);
            $brands[] = $brand;
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $singleResponse = $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/brands?search=SP_TEST_5811_PERF_1&per_page=15')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $singleQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame('editor', $singleResponse->json('data.0.current_user_role'));
        $this->assertSame(1, $singleResponse->json('meta.total'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $multiResponse = $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/brands?search=SP_TEST_5811_PERF_&per_page=15')
            ->assertOk()
            ->assertJsonCount(5, 'data');
        $multiQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(5, $multiResponse->json('meta.total'));
        $this->assertSame($singleQueries, $multiQueries);
    }
}
