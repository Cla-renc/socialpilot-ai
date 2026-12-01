<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MonotonicClock;
use App\Services\TrendResearchProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;

class InternalOpsController extends Controller
{
    /**
     * Execute a bounded operations cycle: run scheduler checks and process a bounded queue batch.
     */
    public function cycle(Request $request, TrendResearchProcessor $trendProcessor, MonotonicClock $clock): JsonResponse
    {
        // 1. Timing-safe authentication
        $configuredSecret = (string) config('services.ops.cron_secret', env('INTERNAL_CRON_SECRET', ''));
        if ($configuredSecret === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Internal operations secret is not configured on the server.',
            ], 503);
        }

        $headerToken = (string) $request->bearerToken();
        if ($headerToken === '') {
            $headerToken = (string) $request->header('X-Ops-Secret', '');
        }

        if ($headerToken === '' || !hash_equals($configuredSecret, $headerToken)) {
            Log::warning('Unauthorized access attempt to internal ops cycle endpoint', [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return response()->json([
                'status' => 'unauthorized',
                'message' => 'Invalid or missing internal operation credentials.',
            ], 401);
        }

        // 2. Prevent overlapping execution with an atomic cache lock (expires in 60s)
        $lock = Cache::lock('internal_ops_cycle_lock', 60);

        if (!$lock->get()) {
            return response()->json([
                'status' => 'locked',
                'message' => 'An operational cycle is already in progress.',
            ], 429);
        }

        $startTime = $clock->nowSeconds();
        $cycleBudgetSeconds = max(15, min(50, (int) config('services.trends.cycle_budget_seconds', 42)));
        $scheduleOutput = new BufferedOutput();
        $queueOutput = new BufferedOutput();
        $scheduleExitCode = null;
        $queueExitCode = null;

        try {
            // 3. Phase 1: Execute bounded research scheduling only (never unrestricted schedule:run)
            $remainingBeforeSchedule = $cycleBudgetSeconds - ($clock->nowSeconds() - $startTime);
            if ($remainingBeforeSchedule >= 5) {
                $scheduleExitCode = Artisan::call('trends:schedule', [], $scheduleOutput);
            } else {
                $scheduleExitCode = 0;
            }

            // 4. Phase 2: Execute Bounded Trend Research Processing (with stale recovery)
            $elapsedAfterSchedule = $clock->nowSeconds() - $startTime;
            $researchBudget = min(18, max(0, (int) floor($cycleBudgetSeconds - $elapsedAfterSchedule - 2)));
            if ($researchBudget >= 5) {
                $trendResearchSummary = $trendProcessor->processPending(maxJobs: 1, maxSeconds: $researchBudget);
            } else {
                $trendResearchSummary = [
                    'processed' => 0,
                    'completed' => 0,
                    'partial' => 0,
                    'failed' => 0,
                    'stale_recovered' => 0,
                    'stale_failed' => 0,
                    'duration_seconds' => 0.0,
                    'jobs' => [],
                ];
            }

            // 5. Phase 3: Execute Bounded Queue Worker on 'default' queue only (never trend-research)
            $elapsedAfterResearch = $clock->nowSeconds() - $startTime;
            $queueBudget = min(15, max(0, (int) floor($cycleBudgetSeconds - $elapsedAfterResearch)));
            if ($queueBudget >= 2) {
                $queueExitCode = Artisan::call('queue:work', [
                    '--queue' => 'default',
                    '--stop-when-empty' => true,
                    '--max-jobs' => 10,
                    '--max-time' => $queueBudget,
                    '--tries' => 3,
                ], $queueOutput);
            } else {
                $queueExitCode = 0;
            }

            $duration = round($clock->nowSeconds() - $startTime, 3);
            $memoryPeakMb = round(memory_get_peak_usage(true) / 1024 / 1024, 2);

            $responsePayload = [
                'status' => 'success',
                'timestamp' => now()->toIso8601String(),
                'duration_seconds' => $duration,
                'memory_peak_mb' => $memoryPeakMb,
                'scheduler' => [
                    'exit_code' => $scheduleExitCode,
                    'output' => trim($scheduleOutput->fetch()),
                ],
                'trend_research' => $trendResearchSummary,
                'queue' => [
                    'exit_code' => $queueExitCode,
                    'output' => trim($queueOutput->fetch()),
                ],
            ];

            Log::info('Internal ops cycle completed successfully', [
                'duration' => $duration,
                'memory_peak_mb' => $memoryPeakMb,
                'scheduler_exit' => $scheduleExitCode,
                'trend_research_processed' => $trendResearchSummary['processed'],
                'queue_exit' => $queueExitCode,
            ]);

            return response()->json($responsePayload, 200);
        } catch (\Throwable $e) {
            Log::error('Internal ops cycle encountered an error', [
                'exception_class' => $e::class,
                'message' => $this->sanitizeErrorMessage($e->getMessage()),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Operational cycle failed due to an internal error.',
            ], 500);
        } finally {
            $lock->release();
        }
    }

    private function sanitizeErrorMessage(string $message): string
    {
        $sanitized = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [REDACTED]', $message) ?? $message;

        return preg_replace(
            '/([?&](?:api_key|key|access_token|token|secret|password)=)[^&\s]+/i',
            '$1[REDACTED]',
            $sanitized
        ) ?? $sanitized;
    }
}
