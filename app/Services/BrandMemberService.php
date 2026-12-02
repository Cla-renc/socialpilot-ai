<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\BrandMember;
use App\Models\User;
use Illuminate\Support\Arr;

class BrandMemberService
{
    protected array $rolePermissions = [
        'owner' => ['read', 'write', 'approve', 'manage_members'],
        'admin' => ['read', 'write', 'approve', 'manage_members'],
        'editor' => ['read', 'write'],
        'reviewer' => ['read', 'approve'],
        'viewer' => ['read'],
    ];

    public function inviteMember(Brand $brand, User $inviter, array $data): BrandMember
    {
        $user = User::query()->where('email', $data['email'])->firstOrFail();

        if ($brand->user_id === $user->id) {
            throw new \RuntimeException('The brand owner already has full access.');
        }

        $role = $data['role'] ?? 'editor';
        if ($role === 'owner' || ! array_key_exists($role, $this->rolePermissions)) {
            throw new \InvalidArgumentException('Cannot assign owner or unsupported role via member invitation.');
        }

        $existing = BrandMember::query()
            ->where('brand_id', $brand->id)
            ->where('user_id', $user->id)
            ->first();

        if ($existing && $existing->role === 'owner') {
            throw new \RuntimeException('Existing owner membership cannot be modified through invitation.');
        }

        $permissions = $this->rolePermissions[$role];

        return BrandMember::query()->updateOrCreate(
            ['brand_id' => $brand->id, 'user_id' => $user->id],
            [
                'role' => $role,
                'permissions' => $permissions,
                'status' => $data['status'] ?? 'active',
                'invited_by' => $inviter->id,
                'joined_at' => now(),
            ]
        );
    }

    public function updateMemberRole(BrandMember $member, array $data): BrandMember
    {
        $role = $data['role'] ?? $member->role;
        if ($role === 'owner' || ! array_key_exists($role, $this->rolePermissions)) {
            throw new \InvalidArgumentException('Cannot assign owner or unsupported role.');
        }

        if ($member->user_id === $member->brand->user_id || $member->role === 'owner') {
            throw new \RuntimeException('Owner membership cannot be modified through member role updates.');
        }

        $member->fill([
            'role' => $role,
            'permissions' => Arr::get($this->rolePermissions, $role, $this->rolePermissions['editor']),
        ]);
        $member->save();

        return $member->fresh();
    }
}
