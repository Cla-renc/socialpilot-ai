<?php

namespace Tests\Feature\Api\V1;

use App\Models\Brand;
use App\Models\BrandMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class BrandMemberAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cross_brand_member_targeting_is_blocked_for_update_and_delete(): void
    {
        $owner = User::factory()->create();
        $adminA = User::factory()->create();
        $memberAUser = User::factory()->create();
        $memberBUser = User::factory()->create();
        $unrelated = User::factory()->create();

        $brandA = Brand::factory()->create(['user_id' => $owner->id]);
        $brandB = Brand::factory()->create(['user_id' => $owner->id]);

        $adminAMembership = BrandMember::create([
            'brand_id' => $brandA->id,
            'user_id' => $adminA->id,
            'role' => 'admin',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        // Also make adminA an admin of brandB to verify route-brand scoping even when actor has rights on both
        BrandMember::create([
            'brand_id' => $brandB->id,
            'user_id' => $adminA->id,
            'role' => 'admin',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $memberA = BrandMember::create([
            'brand_id' => $brandA->id,
            'user_id' => $memberAUser->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $memberB = BrandMember::create([
            'brand_id' => $brandB->id,
            'user_id' => $memberBUser->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        // Brand A admin can update a member of Brand A
        $this->actingAs($adminA, 'sanctum')
            ->putJson("/api/v1/brands/{$brandA->id}/members/{$memberA->id}", [
                'role' => 'editor',
            ])
            ->assertOk()
            ->assertJsonPath('data.brand_id', $brandA->id)
            ->assertJsonPath('data.role', 'editor');

        // Brand A admin cannot update Brand B member via Brand A endpoint (even with tampered brand_id)
        $this->actingAs($adminA, 'sanctum')
            ->putJson("/api/v1/brands/{$brandA->id}/members/{$memberB->id}", [
                'brand_id' => $brandB->id,
                'role' => 'editor',
            ])
            ->assertNotFound();

        // Owner cannot delete Brand B member via Brand A endpoint
        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/brands/{$brandA->id}/members/{$memberB->id}")
            ->assertNotFound();

        // Brand B member cannot target Brand A member
        $this->actingAs($memberBUser, 'sanctum')
            ->putJson("/api/v1/brands/{$brandB->id}/members/{$memberA->id}", [
                'role' => 'admin',
            ])
            ->assertNotFound();

        $this->actingAs($memberBUser, 'sanctum')
            ->putJson("/api/v1/brands/{$brandA->id}/members/{$memberA->id}", [
                'role' => 'admin',
            ])
            ->assertForbidden();

        // Missing member ID returns 404
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brandA->id}/members/999999", [
                'role' => 'editor',
            ])
            ->assertNotFound();

        // Unrelated user is denied
        $this->actingAs($unrelated, 'sanctum')
            ->putJson("/api/v1/brands/{$brandA->id}/members/{$memberA->id}", [
                'role' => 'admin',
            ])
            ->assertForbidden();

        $this->actingAs($unrelated, 'sanctum')
            ->deleteJson("/api/v1/brands/{$brandA->id}/members/{$memberA->id}")
            ->assertForbidden();

        // State integrity assertions
        $this->assertDatabaseHas('brand_members', [
            'id' => $memberB->id,
            'brand_id' => $brandB->id,
            'role' => 'viewer',
        ]);
        $this->assertDatabaseHas('brand_members', [
            'id' => $memberA->id,
            'brand_id' => $brandA->id,
            'role' => 'editor',
        ]);
        $this->assertDatabaseHas('brand_members', [
            'id' => $adminAMembership->id,
            'brand_id' => $brandA->id,
            'role' => 'admin',
        ]);
        $this->assertDatabaseHas('brands', [
            'id' => $brandA->id,
            'user_id' => $owner->id,
        ]);
        $this->assertDatabaseHas('brands', [
            'id' => $brandB->id,
            'user_id' => $owner->id,
        ]);
    }

    public function test_unauthenticated_visitor_is_denied_member_management(): void
    {
        $owner = User::factory()->create();
        $memberUser = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);
        $member = BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $memberUser->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $this->getJson("/api/v1/brands/{$brand->id}/members")->assertUnauthorized();
        $this->postJson("/api/v1/brands/{$brand->id}/members", [
            'email' => $memberUser->email,
            'role' => 'editor',
        ])->assertUnauthorized();
        $this->putJson("/api/v1/brands/{$brand->id}/members/{$member->id}", [
            'role' => 'editor',
        ])->assertUnauthorized();
        $this->deleteJson("/api/v1/brands/{$brand->id}/members/{$member->id}")->assertUnauthorized();

        $this->assertDatabaseHas('brand_members', [
            'id' => $member->id,
            'role' => 'viewer',
        ]);
    }

    public function test_role_assignment_blocks_owner_escalation_and_enforces_role_boundaries(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $pendingAdmin = User::factory()->create();
        $editor = User::factory()->create();
        $viewer = User::factory()->create();
        $targetUser = User::factory()->create();
        $unrelated = User::factory()->create();

        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $admin->id,
            'role' => 'admin',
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
            'user_id' => $editor->id,
            'role' => 'editor',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);
        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $viewer->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);
        $targetMember = BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $targetUser->id,
            'role' => 'viewer',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        // Admin can assign permitted non-owner roles
        foreach (['editor', 'reviewer', 'admin', 'viewer'] as $allowedRole) {
            $this->actingAs($admin, 'sanctum')
                ->putJson("/api/v1/brands/{$brand->id}/members/{$targetMember->id}", [
                    'role' => $allowedRole,
                ])
                ->assertOk()
                ->assertJsonPath('data.role', $allowedRole);
        }

        // Admin cannot assign 'owner' via HTTP (422) or Policy (false)
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/members/{$targetMember->id}", [
                'role' => 'owner',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);

        $this->assertFalse(Gate::forUser($admin)->allows('update', [$targetMember, 'owner']));
        $this->assertFalse(Gate::forUser($owner)->allows('update', [$targetMember, 'owner']));

        // Invalid role rejected
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/members/{$targetMember->id}", [
                'role' => 'superadmin',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);

        // Editor, viewer, pending admin, and unrelated user cannot change roles
        foreach ([$editor, $viewer, $pendingAdmin, $unrelated] as $actor) {
            $this->actingAs($actor, 'sanctum')
                ->putJson("/api/v1/brands/{$brand->id}/members/{$targetMember->id}", [
                    'role' => 'editor',
                ])
                ->assertForbidden();
        }

        // Owner retains ability to update non-owner roles and remove non-owner members
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/members/{$targetMember->id}", [
                'role' => 'reviewer',
            ])
            ->assertOk()
            ->assertJsonPath('data.role', 'reviewer');

        $this->assertDatabaseHas('brand_members', [
            'id' => $targetMember->id,
            'role' => 'reviewer',
        ]);
        $this->assertDatabaseHas('brands', [
            'id' => $brand->id,
            'user_id' => $owner->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/brands/{$brand->id}/members/{$targetMember->id}")
            ->assertOk();

        $this->assertDatabaseMissing('brand_members', ['id' => $targetMember->id]);
    }

    public function test_final_owner_cannot_be_demoted_or_deleted_via_member_endpoints(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $brand = Brand::factory()->create(['user_id' => $owner->id]);

        BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $admin->id,
            'role' => 'admin',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        $ownerMember = BrandMember::create([
            'brand_id' => $brand->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'status' => 'active',
            'invited_by' => $owner->id,
        ]);

        // Admin cannot demote owner member
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/members/{$ownerMember->id}", [
                'role' => 'viewer',
            ])
            ->assertForbidden();

        // Owner cannot accidentally demote or delete own owner membership
        $this->actingAs($owner, 'sanctum')
            ->putJson("/api/v1/brands/{$brand->id}/members/{$ownerMember->id}", [
                'role' => 'viewer',
            ])
            ->assertForbidden();

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/brands/{$brand->id}/members/{$ownerMember->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('brand_members', [
            'id' => $ownerMember->id,
            'user_id' => $owner->id,
            'role' => 'owner',
        ]);
        $this->assertDatabaseHas('brands', [
            'id' => $brand->id,
            'user_id' => $owner->id,
        ]);
    }
}
