<?php

namespace App\Policies;

use App\Models\Brand;
use App\Models\User;

class BrandPolicy
{
    public function view(User $user, Brand $brand): bool
    {
        return $brand->user_id === $user->id
            || $brand->members()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->exists();
    }

    public function update(User $user, Brand $brand): bool
    {
        return $brand->user_id === $user->id;
    }

    public function delete(User $user, Brand $brand): bool
    {
        return $brand->user_id === $user->id;
    }

    public function manageMembers(User $user, Brand $brand): bool
    {
        return $brand->user_id === $user->id
            || $brand->members()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->whereIn('role', ['admin', 'owner'])
                ->exists();
    }

    public function requestApproval(User $user, Brand $brand): bool
    {
        return $brand->user_id === $user->id
            || $brand->members()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->whereIn('role', ['owner', 'admin', 'editor'])
                ->exists();
    }

    public function approve(User $user, Brand $brand): bool
    {
        return $brand->user_id === $user->id
            || $brand->members()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->whereIn('role', ['owner', 'admin', 'reviewer'])
                ->exists();
    }
}
