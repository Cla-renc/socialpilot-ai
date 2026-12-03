<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Brand;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class BrandResource extends JsonResource
{
    private const RECOGNIZED_MEMBER_ROLES = ['admin', 'editor', 'reviewer', 'viewer'];

    private const RECOGNIZED_MEMBERSHIP_STATUSES = ['active', 'pending', 'suspended', 'revoked'];

    public function toArray(Request $request): array
    {
        $brand = $this->resource;
        $callerAccess = self::resolveCallerAccess($brand, $request->user());

        return [
            'id' => $brand->id,
            'user_id' => $brand->user_id,
            'name' => $brand->name,
            'description' => $brand->description,
            'category' => $brand->category,
            'industry' => $brand->industry ?? $brand->category,
            'niche' => $brand->niche,
            'website_url' => $brand->website_url,
            'audience' => $brand->audience,
            'target_age_group' => $brand->target_age_group,
            'audience_interests' => $brand->audience_interests,
            'region' => $brand->region,
            'language' => $brand->language,
            'tone' => $brand->tone,
            'status' => $brand->status,
            'logo_url' => $brand->logo_url,
            'connected_accounts_count' => $brand->connected_accounts_count ?? 0,
            'current_user_role' => $callerAccess['current_user_role'],
            'current_user_membership_status' => $callerAccess['current_user_membership_status'],
            'permissions' => $callerAccess['permissions'],
            'settings' => $brand->settings ? [
                'brand_voice' => $brand->settings->brand_voice,
                'writing_style' => $brand->settings->writing_style,
                'content_formats' => $brand->settings->content_formats,
                'brand_colours' => $brand->settings->brand_colours,
                'publishing_frequency' => $brand->settings->publishing_frequency,
                'timezone' => $brand->settings->timezone,
                'brand_personality' => $brand->settings->brand_personality,
                'brand_values' => $brand->settings->brand_values,
                'brand_keywords' => $brand->settings->brand_keywords,
                'topics_to_avoid' => $brand->settings->topics_to_avoid,
                'content_restrictions' => $brand->settings->content_restrictions,
                'hashtag_preferences' => $brand->settings->hashtag_preferences,
                'preferred_publishing_times' => $brand->settings->preferred_publishing_times,
                'marketing_objectives' => $brand->settings->marketing_objectives,
                'content_preferences' => $brand->settings->content_preferences,
            ] : null,
            'created_at' => $brand->created_at?->toISOString(),
            'updated_at' => $brand->updated_at?->toISOString(),
        ];
    }

    /**
     * Resolve caller-specific role, membership status, and policy-backed permissions.
     *
     * @return array{
     *     current_user_role: ?string,
     *     current_user_membership_status: ?string,
     *     permissions: array<string, bool>
     * }
     */
    public static function resolveCallerAccess(Brand $brand, ?User $user): array
    {
        if ($user === null) {
            return [
                'current_user_role' => null,
                'current_user_membership_status' => null,
                'permissions' => self::emptyPermissions(),
            ];
        }

        if ((int) $brand->user_id === (int) $user->id) {
            $canView = Gate::forUser($user)->allows('view', $brand);
            $canUpdate = Gate::forUser($user)->allows('update', $brand);
            $canDelete = Gate::forUser($user)->allows('delete', $brand);
            $canManageMembers = Gate::forUser($user)->allows('manageMembers', $brand);
            $canRequestApproval = Gate::forUser($user)->allows('requestApproval', $brand);
            $canApprove = Gate::forUser($user)->allows('approve', $brand);

            return [
                'current_user_role' => 'owner',
                'current_user_membership_status' => null,
                'permissions' => [
                    'view_brand' => $canView,
                    'edit_brand' => $canUpdate,
                    'manage_brand_settings' => $canUpdate,
                    'delete_brand' => $canDelete,
                    'manage_brand_members' => $canManageMembers,
                    'view_posts' => $canView,
                    'create_posts' => true,
                    'view_content_drafts' => $canView,
                    'create_content_drafts' => true,
                    'edit_content_drafts' => true,
                    'delete_content_drafts' => true,
                    'request_approval' => $canRequestApproval,
                    'approve_content' => $canApprove,
                ],
            ];
        }

        $members = $brand->relationLoaded('members')
            ? $brand->members->where('user_id', $user->id)->values()
            : $brand->members()->where('user_id', $user->id)->get();

        // Fail closed when no membership exists or when conflicting rows exist.
        if ($members->count() !== 1) {
            return [
                'current_user_role' => null,
                'current_user_membership_status' => null,
                'permissions' => self::emptyPermissions(),
            ];
        }

        $membership = $members->first();
        $rawRole = is_string($membership->role) ? $membership->role : null;
        $rawStatus = is_string($membership->status) ? $membership->status : null;

        $isRecognizedRole = in_array($rawRole, self::RECOGNIZED_MEMBER_ROLES, true);
        $isRecognizedStatus = in_array($rawStatus, self::RECOGNIZED_MEMBERSHIP_STATUSES, true);

        if (! $isRecognizedRole || ! $isRecognizedStatus) {
            return [
                'current_user_role' => null,
                'current_user_membership_status' => $isRecognizedStatus ? $rawStatus : null,
                'permissions' => self::emptyPermissions(),
            ];
        }

        if ($rawStatus !== 'active') {
            return [
                'current_user_role' => $rawRole,
                'current_user_membership_status' => $rawStatus,
                'permissions' => self::emptyPermissions(),
            ];
        }

        return [
            'current_user_role' => $rawRole,
            'current_user_membership_status' => 'active',
            'permissions' => [
                'view_brand' => true,
                'edit_brand' => false,
                'manage_brand_settings' => false,
                'delete_brand' => false,
                'manage_brand_members' => $rawRole === 'admin',
                'view_posts' => true,
                'create_posts' => false,
                'view_content_drafts' => true,
                'create_content_drafts' => false,
                'edit_content_drafts' => false,
                'delete_content_drafts' => false,
                'request_approval' => in_array($rawRole, ['admin', 'editor'], true),
                'approve_content' => in_array($rawRole, ['admin', 'reviewer'], true),
            ],
        ];
    }

    /**
     * @return array<string, bool>
     */
    private static function emptyPermissions(): array
    {
        return [
            'view_brand' => false,
            'edit_brand' => false,
            'manage_brand_settings' => false,
            'delete_brand' => false,
            'manage_brand_members' => false,
            'view_posts' => false,
            'create_posts' => false,
            'view_content_drafts' => false,
            'create_content_drafts' => false,
            'edit_content_drafts' => false,
            'delete_content_drafts' => false,
            'request_approval' => false,
            'approve_content' => false,
        ];
    }
}
