<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\BrandContentDraft;
use App\Models\ContentRevision;
use App\Models\ContentTrendSource;
use App\Models\ContentVariation;
use App\Models\TrendRecommendation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrendRecommendationPromotionService
{
    public function __construct(
        protected DashboardNotificationService $notificationService,
    ) {}

    /**
     * Promote a TrendRecommendation to a BrandContentDraft.
     *
     * @param  User  $user
     * @param  Brand  $brand
     * @param  TrendRecommendation  $recommendation
     * @param  array  $options  Optional overrides (e.g. platform, selected hook)
     * @return array{draft: BrandContentDraft, already_promoted: bool, message: string}
     */
    public function promote(User $user, Brand $brand, TrendRecommendation $recommendation, array $options = []): array
    {
        // 1. Authorization checks
        if ($brand->user_id !== $user->id) {
            abort(404, 'Brand not found.');
        }

        if ($recommendation->brand_id !== $brand->id) {
            abort(404, 'Recommendation not found.');
        }

        // 2. Validate recommendation content
        $contentPackage = $recommendation->content_package;
        if (empty($contentPackage) || (! is_array($contentPackage))) {
            throw ValidationException::withMessages([
                'recommendation' => 'The selected recommendation contains no usable content package.',
            ]);
        }

        $hasAngle = ! empty($contentPackage['recommended_angle']);
        $hasHooks = ! empty($contentPackage['alternative_hooks']) && is_array($contentPackage['alternative_hooks']);
        $hasCaption = ! empty($contentPackage['draft_caption']);

        if (! $hasAngle && ! $hasHooks && ! $hasCaption) {
            throw ValidationException::withMessages([
                'recommendation' => 'Recommendation content package has no valid angle, hook, or caption to promote.',
            ]);
        }

        // 3. Fast-path idempotency check: already promoted?
        $existingDraft = null;
        if (! empty($recommendation->promoted_draft_id)) {
            $existingDraft = BrandContentDraft::where('id', $recommendation->promoted_draft_id)
                ->where('brand_id', $brand->id)
                ->first();
        }

        if (! $existingDraft) {
            $existingDraft = BrandContentDraft::where('recommendation_id', $recommendation->id)
                ->where('brand_id', $brand->id)
                ->first();
        }

        if ($existingDraft) {
            // Ensure recommendation points to this draft
            if ($recommendation->promoted_draft_id !== $existingDraft->id || $recommendation->status !== 'used') {
                $recommendation->update([
                    'promoted_draft_id' => $existingDraft->id,
                    'status' => 'used',
                ]);
            }

            return [
                'draft' => $existingDraft->fresh(['variations', 'revisions', 'trendSources']),
                'already_promoted' => true,
                'message' => 'Recommendation has already been promoted to a draft.',
            ];
        }

        // 4. Content mapping and defaults
        $topicTitle = $recommendation->topic?->title;
        $title = ! empty($options['title'])
            ? $options['title']
            : ($topicTitle ?: ($contentPackage['recommended_angle'] ?? $brand->name.' Post'));

        $rawPlatform = $options['platform'] ?? $recommendation->target_platform ?? 'cross_platform';
        $platform = in_array(strtolower($rawPlatform), ['cross_platform', 'all', '']) ? 'linkedin' : strtolower($rawPlatform);

        $format = $options['format'] ?? $recommendation->suggested_format ?? 'post';

        $altHooks = is_array($contentPackage['alternative_hooks'] ?? null)
            ? $contentPackage['alternative_hooks']
            : [];

        $selectedHook = ! empty($options['hook'])
            ? $options['hook']
            : ($altHooks[0] ?? null);

        $caption = $contentPackage['draft_caption'] ?? null;
        $cta = $contentPackage['call_to_action'] ?? null;
        $hashtags = is_array($contentPackage['hashtags'] ?? null) ? $contentPackage['hashtags'] : [];

        // Build body
        if (! empty($contentPackage['draft_caption'])) {
            $body = $contentPackage['draft_caption'];
        } else {
            $bodyLines = [];
            if ($selectedHook) {
                $bodyLines[] = $selectedHook;
            }
            if (! empty($contentPackage['recommended_angle'])) {
                $bodyLines[] = $contentPackage['recommended_angle'];
            }
            if (! empty($recommendation->explanation['why_it_matters'])) {
                $bodyLines[] = "Why this matters: {$recommendation->explanation['why_it_matters']}";
            }
            if ($cta) {
                $bodyLines[] = $cta;
            }
            $body = implode("\n\n", $bodyLines);
        }

        $metadata = [
            'source_recommendation_id' => $recommendation->id,
            'trend_topic_id' => $recommendation->trend_topic_id,
            'cluster_id' => $recommendation->cluster_id,
            'relevance_classification' => $recommendation->relevance_classification,
            'relevance_score' => $recommendation->score,
            'recommended_angle' => $contentPackage['recommended_angle'] ?? null,
            'alternative_hooks' => $altHooks,
            'platform_concepts' => $contentPackage['platform_concepts'] ?? [],
            'why_it_matters' => $recommendation->explanation['why_it_matters'] ?? null,
            'promoted_at' => now()->toIso8601String(),
            'promoted_by' => $user->id,
        ];

        // 5. Transactional persistence with concurrency lock
        $draft = DB::transaction(function () use (
            $user,
            $brand,
            $recommendation,
            $title,
            $platform,
            $format,
            $selectedHook,
            $body,
            $caption,
            $cta,
            $hashtags,
            $metadata,
            $altHooks
        ) {
            // Lock recommendation record to serialize concurrent promotion attempts
            $lockedRec = TrendRecommendation::where('id', $recommendation->id)->lockForUpdate()->firstOrFail();

            // Double check within transaction
            if (! empty($lockedRec->promoted_draft_id)) {
                $existing = BrandContentDraft::where('id', $lockedRec->promoted_draft_id)->first();
                if ($existing) {
                    return $existing;
                }
            }

            $existing = BrandContentDraft::where('recommendation_id', $lockedRec->id)->first();
            if ($existing) {
                $lockedRec->update([
                    'promoted_draft_id' => $existing->id,
                    'status' => 'used',
                ]);

                return $existing;
            }

            try {
                $newDraft = BrandContentDraft::create([
                    'user_id' => $user->id,
                    'brand_id' => $brand->id,
                    'recommendation_id' => $lockedRec->id,
                    'title' => $title,
                    'platform' => $platform,
                    'content_type' => 'post',
                    'content_format' => $format,
                    'objective' => 'trend_jack',
                    'category' => $lockedRec->topic?->category ?? 'thought_leadership',
                    'status' => 'draft',
                    'prompt' => "Promoted from trend recommendation #{$lockedRec->id}: {$title}",
                    'hook' => $selectedHook,
                    'body' => $body,
                    'caption' => $caption,
                    'call_to_action' => $cta,
                    'hashtags' => $hashtags,
                    'quality_score' => $lockedRec->score,
                    'quality_evaluation' => [
                        'classification' => $lockedRec->relevance_classification,
                        'timeliness' => 'high',
                        'momentum' => $lockedRec->topic?->momentum ?? 'high',
                    ],
                    'ai_provider' => 'socialpilot-trend-engine',
                    'ai_model' => 'trend-recommendation-v1',
                    'is_ai_generated' => true,
                    'metadata' => $metadata,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Concurrency fallback if another thread committed first
                $existing = BrandContentDraft::where('recommendation_id', $lockedRec->id)->firstOrFail();
                $lockedRec->update([
                    'promoted_draft_id' => $existing->id,
                    'status' => 'used',
                ]);

                return $existing;
            }

            // Create initial revision (Revision 1)
            ContentRevision::create([
                'draft_id' => $newDraft->id,
                'user_id' => $user->id,
                'revision_number' => 1,
                'action' => 'promoted_from_trend_recommendation',
                'instructions' => "Promoted from trend recommendation #{$lockedRec->id}",
                'title' => $newDraft->title,
                'hook' => $newDraft->hook,
                'body' => $newDraft->body,
                'caption' => $newDraft->caption,
                'call_to_action' => $newDraft->call_to_action,
                'hashtags' => $newDraft->hashtags,
                'quality_score' => $newDraft->quality_score,
            ]);

            // Link ContentTrendSource if topic exists
            if ($lockedRec->trend_topic_id) {
                ContentTrendSource::firstOrCreate([
                    'draft_id' => $newDraft->id,
                    'trending_topic_id' => $lockedRec->trend_topic_id,
                ], [
                    'relationship_type' => 'primary',
                ]);
            }

            // Create variations for alternative hooks if available
            if (! empty($altHooks)) {
                foreach ($altHooks as $idx => $hookText) {
                    ContentVariation::create([
                        'draft_id' => $newDraft->id,
                        'user_id' => $user->id,
                        'brand_id' => $brand->id,
                        'style' => match ($idx) {
                            0 => 'contrarian_hook',
                            1 => 'question_hook',
                            2 => 'story_hook',
                            default => 'hook_variation_'.($idx + 1),
                        },
                        'title' => $newDraft->title,
                        'hook' => $hookText,
                        'body' => $hookText."\n\n".($metadata['recommended_angle'] ?? ''),
                        'caption' => $caption,
                        'call_to_action' => $cta,
                        'hashtags' => $hashtags,
                        'quality_score' => $newDraft->quality_score,
                        'quality_evaluation' => [],
                        'is_selected' => ($hookText === $selectedHook),
                    ]);
                }
            }

            // Update recommendation to 'used' with pointer to new draft
            $lockedRec->update([
                'status' => 'used',
                'promoted_draft_id' => $newDraft->id,
            ]);

            return $newDraft;
        });

        // 6. Post-transaction notification
        $this->notificationService->notify(
            $user,
            'Recommendation Promoted',
            "Trend recommendation '{$draft->title}' was promoted to a draft for {$brand->name}.",
            $brand->id,
            "/brands/{$brand->id}/content/{$draft->id}"
        );

        return [
            'draft' => $draft->fresh(['variations', 'revisions', 'trendSources']),
            'already_promoted' => false,
            'message' => 'Recommendation successfully promoted to draft.',
        ];
    }
}
