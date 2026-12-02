<?php

namespace Tests\Feature\Api\V1;

use App\Models\Brand;
use App\Models\BrandApprovalRequest;
use App\Models\BrandMember;
use App\Models\BrandPost;
use App\Models\User;
use App\Services\BrandMemberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class BrandInvitationAndMembershipLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_invitation_blocks_owner_role_escalation_at_http_and_service_layers(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $editorUser = User::factory()->create();
        $viewerUser = User::factory()->create();
        $newUser = User::factory()->create();

        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $admin->id,
            'role' => 'admin',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);
        $editorMember = BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $editorUser->id,
            'role' => 'editor',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);
        $viewerMember = BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $viewerUser->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);
        $existingOwnerMember = BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        // Owner and admin cannot invite a user with role: owner
        foreach ([$owner, $admin] as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->postJson("/api/v1/brands/{$brand->id}/members", [
                    'email' => $newUser->email,
                    'role' => 'owner',
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['role']);
        }

        // Existing editor and viewer cannot be promoted to owner via invitation
        foreach ([$editorUser, $viewerUser] as $targetUser) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/v1/brands/{$brand->id}/members", [
                    'email' => $targetUser->email,
                    'role' => 'owner',
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['role']);
        }

        // Direct service-level protection cannot be bypassed
        $service = app(BrandMemberService::class);

        $this->expectException(\InvalidArgumentException::class);
        try {
            $service->inviteMember($brand, $admin, [
                'email' => $newUser->email,
                'role' => 'owner',
            ]);
        } finally {
            $this->assertDatabaseMissing('brand_members', [
                'brand_id' => $brand->id,
                'user_id' => $newUser->id,
            ]);
            $this->assertDatabaseHas('brand_members', [
                'id' => $editorMember->id,
                'role' => 'editor',
            ]);
            $this->assertDatabaseHas('brand_members', [
                'id' => $viewerMember->id,
                'role' => 'viewer',
            ]);
            $this->assertDatabaseHas('brand_members', [
                'id' => $existingOwnerMember->id,
                'role' => 'owner',
            ]);
            $this->assertDatabaseHas('brands', [
                'id' => $brand->id,
                'user_id' => $owner->id,
            ]);
        }
    }

    public function test_service_protects_existing_owner_membership_and_allows_valid_non_owner_invitations(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $secondOwnerRoleUser = User::factory()->create();
        $invitees = [
            'admin' => User::factory()->create(),
            'editor' => User::factory()->create(),
            'reviewer' => User::factory()->create(),
            'viewer' => User::factory()->create(),
        ];

        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $admin->id,
            'role' => 'admin',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        // Legacy/seeded owner-role membership row cannot be overwritten by invitation
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $secondOwnerRoleUser->id,
            'role' => 'owner',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $service = app(BrandMemberService::class);
        $caught = false;
        try {
            $service->inviteMember($brand, $admin, [
                'email' => $secondOwnerRoleUser->email,
                'role' => 'viewer',
            ]);
        } catch (\RuntimeException) {
            $caught = true;
        }
        $this->assertTrue($caught);
        $this->assertDatabaseHas('brand_members', [
            'brand_id' => $brand->id,
            'user_id' => $secondOwnerRoleUser->id,
            'role' => 'owner',
        ]);

        // Valid non-owner invitations work as expected
        foreach ($invitees as $role => $user) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/v1/brands/{$brand->id}/members", [
                    'email' => $user->email,
                    'role' => $role,
                    'status' => 'active',
                ])
                ->assertCreated()
                ->assertJsonPath('data.role', $role);
        }
    }

    public function test_active_membership_policy_and_collaboration_route_enforce_active_status(): void
    {
        $owner = User::factory()->create();
        $activeViewer = User::factory()->create();
        $pendingAdmin = User::factory()->create();
        $suspendedEditor = User::factory()->create();
        $revokedReviewer = User::factory()->create();
        $unrelated = User::factory()->create();

        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $activeViewer->id,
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
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $suspendedEditor->id,
            'role' => 'editor',
            'status' => 'suspended',
            'invited_by' => $owner->id,
        ]);
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $revokedReviewer->id,
            'role' => 'reviewer',
            'status' => 'revoked',
            'invited_by' => $owner->id,
        ]);

        // Policy consistency checks
        $this->assertTrue(Gate::forUser($owner)->allows('view', $brand));
        $this->assertTrue(Gate::forUser($owner)->allows('manageMembers', $brand));
        $this->assertTrue(Gate::forUser($activeViewer)->allows('view', $brand));
        $this->assertFalse(Gate::forUser($activeViewer)->allows('manageMembers', $brand));

        foreach ([$pendingAdmin, $suspendedEditor, $revokedReviewer, $unrelated] as $deniedUser) {
            $this->assertFalse(Gate::forUser($deniedUser)->allows('view', $brand));
            $this->assertFalse(Gate::forUser($deniedUser)->allows('manageMembers', $brand));
        }

        // Web collaboration route: owner and active member allowed; inactive/unrelated denied; guest redirected
        $this->actingAs($owner)->get("/brands/{$brand->id}/collaboration")->assertOk();
        $this->actingAs($activeViewer)->get("/brands/{$brand->id}/collaboration")->assertOk();

        foreach ([$pendingAdmin, $suspendedEditor, $revokedReviewer, $unrelated] as $deniedUser) {
            $this->actingAs($deniedUser)->get("/brands/{$brand->id}/collaboration")->assertForbidden();
        }

        // API pending admin cannot list or invite members
        $this->actingAs($pendingAdmin, 'sanctum')
            ->getJson("/api/v1/brands/{$brand->id}/members")
            ->assertForbidden();

        $this->actingAs($pendingAdmin, 'sanctum')
            ->postJson("/api/v1/brands/{$brand->id}/members", [
                'email' => $unrelated->email,
                'role' => 'viewer',
            ])
            ->assertForbidden();
    }

    public function test_unauthenticated_visitor_is_redirected_from_web_collaboration(): void
    {
        $owner = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        $this->get("/brands/{$brand->id}/collaboration")->assertRedirect('/login');
    }

    public function test_approval_metadata_records_approver_and_clears_approved_by_when_reset_to_pending(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->create();
        $editor = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $reviewer->id,
            'role' => 'reviewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $editor->id,
            'role' => 'editor',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $post = BrandPost::create([
            'user_id' => $owner->id,
            'brand_id' => $brand->id,
            'provider' => 'internal',
            'platform' => 'linkedin',
            'status' => 'queued',
            'content' => 'Post for approval metadata lifecycle test.',
        ]);

        $approval = BrandApprovalRequest::create([
            'brand_id' => $brand->id,
            'requested_by' => $editor->id,
            'resource_type' => 'brand_post',
            'resource_id' => $post->id,
            'status' => 'pending',
            'notes' => 'Initial review note',
        ]);

        // Approve -> records reviewer
        $this->actingAs($reviewer, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
                'status' => 'approved',
                'notes' => 'Looks good',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', $reviewer->id);

        // Unauthorized editor cannot reset to pending
        $this->actingAs($editor, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
                'status' => 'pending',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('brand_approval_requests', [
            'id' => $approval->id,
            'status' => 'approved',
            'approved_by' => $reviewer->id,
        ]);

        // Owner resets to pending -> clears approved_by to null
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/approval-requests/{$approval->id}", [
                'status' => 'pending',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.approved_by', null);

        $this->assertDatabaseHas('brand_approval_requests', [
            'id' => $approval->id,
            'status' => 'pending',
            'approved_by' => null,
            'notes' => 'Looks good',
        ]);
    }
}
