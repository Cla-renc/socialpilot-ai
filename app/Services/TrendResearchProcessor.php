<?php

namespace App\Services;

use App\Jobs\RunTrendResearch;
use App\Models\TrendResearchJob;
use Illuminate\Support\Facades\DB;
use Throwable;

class TrendResearchProcessor
{
    public const DEFAULT_LEASE_SECONDS = 120;

    public const DEFAULT_MAX_ATTEMPTS = 3;

    /**
     * Recover stale running jobs whose lease has expired.
     *
     * @return array{requeued: int, failed: int}
     */
    public function recoverStaleJobs(
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    ): array {
        $cutoff = now()->subSeconds($leaseSeconds);

        $candidateIds = TrendResearchJob::query()
            ->where('status', 'running')
            ->where(function ($query) use ($cutoff): void {
                $query->where('lease_expires_at', '<', now())
                    ->orWhere(function ($legacy) use ($cutoff): void {
                        $legacy->whereNull('lease_expires_at')
                            ->where('started_at', '<', $cutoff);
                    });
            })
            ->pluck('id');

        $requeued = 0;
        $failed = 0;

        foreach ($candidateIds as $id) {
            DB::transaction(function () use ($id, $leaseSeconds, $maxAttempts, &$requeued, &$failed): void {
                $job = TrendResearchJob::query()->whereKey($id)->lockForUpdate()->first();
                if (! $job || ! $job->isStale($leaseSeconds)) {
                    return;
                }

                if ((int) $job->attempts >= $maxAttempts) {
                    $job->update([
                        'status' => 'failed',
                        'result_state' => 'timed_out',
                        'lease_expires_at' => null,
                        'last_heartbeat_at' => now(),
                        'completed_at' => now(),
                        'error_message' => 'Research job timed out after maximum recovery attempts.',
                    ]);
                    $failed++;

                    return;
                }

                $job->update([
                    'status' => 'queued',
                    'lease_expires_at' => null,
                    'error_message' => 'Previous processing lease expired; re-queued for safe recovery.',
                ]);
                $requeued++;
            });
        }

        return [
            'requeued' => $requeued,
            'failed' => $failed,
        ];
    }

    /**
     * Atomically claim a specific job for execution.
     * Returns null if already completed, failed, or actively running with a valid lease.
     */
    public function claimSpecificJob(
        int $jobId,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    ): ?TrendResearchJob {
        return DB::transaction(function () use ($jobId, $leaseSeconds, $maxAttempts): ?TrendResearchJob {
            $job = TrendResearchJob::query()->whereKey($jobId)->lockForUpdate()->first();
            if (! $job) {
                return null;
            }

            if (in_array($job->status, ['completed', 'partial', 'failed'], true)) {
                return null;
            }

            if ($job->status === 'running' && ! $job->isStale($leaseSeconds)) {
                return null;
            }

            if ((int) $job->attempts >= $maxAttempts) {
                $job->update([
                    'status' => 'failed',
                    'result_state' => 'timed_out',
                    'lease_expires_at' => null,
                    'last_heartbeat_at' => now(),
                    'completed_at' => now(),
                    'error_message' => 'Research job exceeded maximum processing attempts.',
                ]);

                return null;
            }

            $job->update([
                'status' => 'running',
                'started_at' => $job->started_at ?? now(),
                'last_heartbeat_at' => now(),
                'lease_expires_at' => now()->addSeconds($leaseSeconds),
                'attempts' => ((int) $job->attempts) + 1,
                'error_message' => null,
            ]);

            return $job->fresh(['brand.settings']);
        });
    }

    /**
     * Atomically claim the next oldest queued job.
     */
    public function claimNextQueuedJob(
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    ): ?TrendResearchJob {
        return DB::transaction(function () use ($leaseSeconds, $maxAttempts): ?TrendResearchJob {
            $job = TrendResearchJob::query()
                ->where('status', 'queued')
                ->where('attempts', '<', $maxAttempts)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $job) {
                return null;
            }

            $job->update([
                'status' => 'running',
                'started_at' => $job->started_at ?? now(),
                'last_heartbeat_at' => now(),
                'lease_expires_at' => now()->addSeconds($leaseSeconds),
                'attempts' => ((int) $job->attempts) + 1,
                'error_message' => null,
            ]);

            return $job->fresh(['brand.settings']);
        });
    }

    /**
     * Process a specific job safely (bounded, lock-protected, idempotent).
     */
    public function processJob(
        TrendResearchJob $job,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    ): TrendResearchJob {
        $claimed = $this->claimSpecificJob($job->id, $leaseSeconds, $maxAttempts);
        if (! $claimed) {
            return $job->fresh(['topics.sources']) ?? $job;
        }

        $this->executeClaimed($claimed);

        return $job->fresh(['topics.sources']) ?? $job;
    }

    /**
     * Process a bounded batch of queued trend research jobs.
     *
     * @return array{
     *     processed: int,
     *     completed: int,
     *     partial: int,
     *     failed: int,
     *     stale_recovered: int,
     *     stale_failed: int,
     *     duration_seconds: float,
     *     jobs: array<int, array<string, mixed>>
     * }
     */
    public function processPending(
        int $maxJobs = 3,
        int $maxSeconds = 25,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    ): array {
        $clock = app(MonotonicClock::class);
        $startedAt = $clock->nowSeconds();
        $stale = $this->recoverStaleJobs($leaseSeconds, $maxAttempts);

        $processed = 0;
        $completed = 0;
        $partial = 0;
        $failed = 0;
        $jobReports = [];

        for ($i = 0; $i < $maxJobs; $i++) {
            $remainingSeconds = $maxSeconds - ($clock->nowSeconds() - $startedAt);
            if ($remainingSeconds < 5) {
                break;
            }

            $claimed = $this->claimNextQueuedJob($leaseSeconds, $maxAttempts);
            if (! $claimed) {
                break;
            }

            $httpTimeoutSeconds = max(5, (int) floor($remainingSeconds));
            $this->executeClaimed($claimed, $httpTimeoutSeconds);
            $final = $claimed->fresh() ?? $claimed;
            $processed++;

            match ($final->status) {
                'completed' => $completed++,
                'partial' => $partial++,
                'failed' => $failed++,
                default => null,
            };

            $jobReports[] = [
                'id' => $final->id,
                'brand_id' => $final->brand_id,
                'status' => $final->status,
                'result_state' => $final->result_state,
                'attempts' => $final->attempts,
                'discovered_topic_count' => $final->discovered_topic_count,
            ];
        }

        return [
            'processed' => $processed,
            'completed' => $completed,
            'partial' => $partial,
            'failed' => $failed,
            'stale_recovered' => $stale['requeued'],
            'stale_failed' => $stale['failed'],
            'duration_seconds' => round($clock->nowSeconds() - $startedAt, 3),
            'jobs' => $jobReports,
        ];
    }

    public function executeClaimed(TrendResearchJob $claimed, ?int $httpTimeoutSeconds = null): void
    {
        $job = new RunTrendResearch($claimed->id);

        try {
            $job->executeClaimed($claimed, $httpTimeoutSeconds);
        } catch (Throwable $exception) {
            $job->failed($exception);
        }
    }
}
