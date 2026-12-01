<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\BrandTrendPreference;
use App\Models\TrendFeedback;
use App\Models\TrendRecommendation;
use App\Models\TrendResearchJob;
use App\Models\TrendingTopic;
use App\Services\TrendRecommendationPromotionService;
use App\Services\TrendResearchProcessor;
use App\Services\TrendResearchService;
use App\Services\TrendSourceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TrendIntelligenceController extends Controller
{
    public function __construct(
        private readonly TrendResearchService $research,
        private readonly TrendSourceRegistry $sources,
    ) {}

    public function index(Request $request, Brand $brand): View
    {
        $this->authorizeBrand($request, $brand);
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'max:80'],
            'min_relevance' => ['nullable', 'integer', 'between:0,100'],
            'momentum' => ['nullable', Rule::in(['emerging', 'growing', 'established', 'declining', 'time_sensitive', 'evergreen'])],
            'source' => ['nullable', 'string', 'max:80'],
            'geographic_market' => ['nullable', 'string', 'max:128'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'saved' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['opportunity', 'relevance', 'recent'])],
        ]);
        $topics = $brand->trendingTopics()
            ->with([
                'sources',
                'feedback' => fn ($feedback) => $feedback->where('user_id', $request->user()->id),
            ])
            ->whereDoesntHave('feedback', fn ($feedback) => $feedback
                ->where('user_id', $request->user()->id)
                ->where('feedback_type', 'dismissed'));

        foreach (['category', 'momentum', 'geographic_market'] as $field) {
            if (! empty($validated[$field])) {
                $topics->where($field, $validated[$field]);
            }
        }
        if (isset($validated['min_relevance'])) {
            $topics->where('relevance_score', '>=', $validated['min_relevance']);
        }
        if (! empty($validated['source'])) {
            $topics->whereHas('sources', fn ($sourceQuery) => $sourceQuery->where('source_key', $validated['source']));
        }
        if (! empty($validated['from'])) {
            $topics->whereDate('researched_at', '>=', $validated['from']);
        }
        if (! empty($validated['to'])) {
            $topics->whereDate('researched_at', '<=', $validated['to']);
        }
        if ($request->boolean('saved')) {
            $topics->whereHas('feedback', fn ($feedback) => $feedback
                ->where('user_id', $request->user()->id)
                ->where('feedback_type', 'saved'));
        }

        match ($validated['sort'] ?? 'recent') {
            'opportunity' => $topics->orderByDesc('opportunity_score')->orderByDesc('researched_at'),
            'relevance' => $topics->orderByDesc('relevance_score')->orderByDesc('researched_at'),
            default => $topics->orderByDesc('researched_at'),
        };

        return view('brands.trends.index', [
            'brand' => $brand->loadMissing('settings'),
            'brands' => $request->user()->brands()->orderBy('name')->get(['id', 'name']),
            'topics' => $topics->paginate(20)->withQueryString(),
            'jobs' => $brand->trendResearchJobs()->latest()->limit(5)->get(),
            'categories' => $brand->trendingTopics()->distinct()->orderBy('category')->pluck('category'),
            'categoryOptions' => config('brand.content_categories'),
            'sources' => $this->sources->all(),
            'preference' => $brand->trendPreference()->first(),
            'sourceStatuses' => $this->sources->all(),
            'recommendations' => $brand->trendRecommendations()
                ->with(['topic.sources'])
                ->whereIn('status', ['generated', 'reviewed', 'saved'])
                ->orderByDesc('score')
                ->limit(10)
                ->get(),
            'metrics' => [
                'topics' => $brand->trendingTopics()->count(),
                'high_relevance' => $brand->trendingTopics()->where('relevance_score', '>=', 75)->count(),
                'emerging' => $brand->trendingTopics()->whereIn('momentum', ['emerging', 'growing'])->count(),
                'running' => $brand->trendResearchJobs()->where('status', 'running')->count(),
                'queued' => $brand->trendResearchJobs()->where('status', 'queued')->count(),
            ],
            'lastResearch' => $brand->trendResearchJobs()->latest()->first(),
        ]);
    }

    public function show(Request $request, Brand $brand, TrendingTopic $topic): View
    {
        $this->authorizeBrand($request, $brand);
        abort_unless($topic->brand_id === $brand->id, 404);
        $topic->load([
            'sources',
            'researchJob:id,status,created_at',
            'feedback' => fn ($feedback) => $feedback->where('user_id', $request->user()->id),
        ]);

        return view('brands.trends.show', compact('brand', 'topic'));
    }

    public function startResearch(Request $request, Brand $brand): RedirectResponse
    {
        $this->authorizeBrand($request, $brand);
        $validated = $request->validate([
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', Rule::in([...array_keys(config('brand.content_categories')), 'general'])],
            'geographic_market' => ['nullable', 'string', 'max:128'],
            'days' => ['required', 'integer', Rule::in([7, 30, 90])],
            'sources' => ['nullable', 'array', 'max:10'],
            'sources.*' => ['string', Rule::in($this->sources->allowedSourceKeys())],
            'sync' => ['nullable', 'boolean'],
        ]);
        $sync = $request->boolean('sync', false);
        [$job, $created] = $this->research->start($brand, $request->user(), $validated, $sync);

        $message = $sync
            ? match ($job->status) {
                'completed' => 'Trend research completed.',
                'partial' => 'Trend research completed with source limitations.',
                'failed' => $job->result_state === 'timed_out' ? 'Trend research timed out.' : 'Trend research failed.',
                default => 'Trend research status: '.$job->statusLabel().'.',
            }
            : ($created
                ? 'Trend research accepted and queued. Processing will begin shortly.'
                : ($job->status === 'queued' || $job->status === 'running'
                    ? 'Matching trend research is already '.($job->status === 'queued' ? 'queued' : 'processing').'.'
                    : 'Recent matching trend research results are already available.'));

        return redirect()->route('brands.trends.index', $brand)->with('success', $message);
    }

    public function researchStatus(Request $request, Brand $brand): JsonResponse
    {
        $this->authorizeBrand($request, $brand);
        $job = $brand->trendResearchJobs()->latest('id')->first();

        return response()->json([
            'job' => $job ? $this->serializeJob($job) : null,
            'metrics' => [
                'topics' => $brand->trendingTopics()->count(),
                'high_relevance' => $brand->trendingTopics()->where('relevance_score', '>=', 75)->count(),
                'emerging' => $brand->trendingTopics()->whereIn('momentum', ['emerging', 'growing'])->count(),
                'running' => $brand->trendResearchJobs()->where('status', 'running')->count(),
                'queued' => $brand->trendResearchJobs()->where('status', 'queued')->count(),
            ],
        ]);
    }

    public function runQueuedResearch(
        Request $request,
        Brand $brand,
        TrendResearchJob $researchJob,
        TrendResearchProcessor $processor,
    ): JsonResponse {
        $this->authorizeBrand($request, $brand);
        abort_unless($researchJob->brand_id === $brand->id, 404);

        $updated = $processor->processJob($researchJob);

        return response()->json([
            'job' => $this->serializeJob($updated),
        ]);
    }

    private function serializeJob(TrendResearchJob $job): array
    {
        return [
            'id' => $job->id,
            'status' => $job->status,
            'status_label' => $job->statusLabel(),
            'result_state' => $job->result_state,
            'attempts' => (int) $job->attempts,
            'discovered_topic_count' => (int) $job->discovered_topic_count,
            'provider_summary' => $job->provider_summary,
            'error_message' => $job->error_message,
            'created_at' => $job->created_at?->toIso8601String(),
            'started_at' => $job->started_at?->toIso8601String(),
            'last_heartbeat_at' => $job->last_heartbeat_at?->toIso8601String(),
            'completed_at' => $job->completed_at?->toIso8601String(),
        ];
    }

    public function feedback(Request $request, Brand $brand, TrendingTopic $topic): RedirectResponse
    {
        $this->authorizeBrand($request, $brand);
        abort_unless($topic->brand_id === $brand->id, 404);
        $validated = $request->validate([
            'feedback' => ['required', Rule::in(['relevant', 'irrelevant', 'saved', 'dismissed'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        TrendFeedback::query()->updateOrCreate(
            ['trend_topic_id' => $topic->id, 'user_id' => $request->user()->id],
            ['feedback_type' => $validated['feedback'], 'note' => $validated['note'] ?? null],
        );

        return redirect()->route(
            $validated['feedback'] === 'dismissed' ? 'brands.trends.index' : 'brands.trends.show',
            $validated['feedback'] === 'dismissed' ? $brand : [$brand, $topic],
        )->with('success', 'Trend feedback saved.');
    }

    public function updateRecommendationStatus(Request $request, Brand $brand, TrendRecommendation $recommendation): RedirectResponse
    {
        $this->authorizeBrand($request, $brand);
        abort_unless($recommendation->brand_id === $brand->id, 404);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['generated', 'reviewed', 'saved', 'dismissed', 'used'])],
        ]);

        $recommendation->update(['status' => $validated['status']]);

        return redirect()->route('brands.trends.index', $brand)->with('success', 'Recommendation status updated.');
    }

    public function recommendationFeedback(Request $request, Brand $brand, TrendRecommendation $recommendation): RedirectResponse
    {
        $this->authorizeBrand($request, $brand);
        abort_unless($recommendation->brand_id === $brand->id, 404);
        $validated = $request->validate([
            'feedback' => ['required', Rule::in(['relevant', 'not_relevant'])],
        ]);

        $recommendation->update(['feedback_status' => $validated['feedback']]);

        if ($recommendation->trend_topic_id) {
            TrendFeedback::query()->updateOrCreate(
                ['trend_topic_id' => $recommendation->trend_topic_id, 'user_id' => $request->user()->id],
                ['feedback_type' => $validated['feedback'] === 'relevant' ? 'relevant' : 'irrelevant'],
            );
        }

        return redirect()->route('brands.trends.index', $brand)->with('success', 'Recommendation feedback recorded.');
    }

    public function promoteToDraft(
        Request $request,
        Brand $brand,
        TrendRecommendation $recommendation,
        TrendRecommendationPromotionService $promotionService
    ): RedirectResponse {
        $this->authorizeBrand($request, $brand);
        abort_unless($recommendation->brand_id === $brand->id, 404);

        $validated = $request->validate([
            'platform' => ['nullable', 'string', 'max:32'],
            'format' => ['nullable', 'string', 'max:40'],
            'hook' => ['nullable', 'string'],
        ]);

        $result = $promotionService->promote($request->user(), $brand, $recommendation, $validated);

        return redirect()
            ->route('brands.content.show', [$brand, $result['draft']])
            ->with('success', $result['message']);
    }

    public function updatePreferences(Request $request, Brand $brand): RedirectResponse
    {
        $this->authorizeBrand($request, $brand);
        $validated = $request->validate([
            'research_frequency' => ['required', Rule::in(['manual', 'daily', 'weekly'])],
            'research_time' => ['required_if:research_frequency,daily,weekly', 'nullable', 'date_format:H:i'],
            'timezone' => ['required', 'timezone'],
            'preferred_sources' => ['nullable', 'array', 'max:10'],
            'preferred_sources.*' => ['string', Rule::in($this->sources->allowedSourceKeys())],
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', Rule::in([...array_keys(config('brand.content_categories')), 'general'])],
            'geographic_market' => ['nullable', 'string', 'max:128'],
        ]);
        BrandTrendPreference::query()->updateOrCreate(['brand_id' => $brand->id], $validated);

        return redirect()->route('brands.trends.index', $brand)->with('success', 'Trend research preferences saved.');
    }

    private function authorizeBrand(Request $request, Brand $brand): void
    {
        abort_unless($brand->user_id === $request->user()->id, 404, 'Brand not found.');
    }
}
