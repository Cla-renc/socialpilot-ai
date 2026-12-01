<?php

namespace App\Console\Commands;

use App\Services\TrendResearchProcessor;
use Illuminate\Console\Command;

class ProcessTrendResearch extends Command
{
    protected $signature = 'trends:process
        {--max-jobs=3 : Maximum queued research jobs to process in this cycle}
        {--max-time=25 : Maximum wall-clock seconds for this bounded cycle}';

    protected $description = 'Process a bounded batch of queued trend research jobs safely';

    public function handle(TrendResearchProcessor $processor): int
    {
        $maxJobs = max(1, min(10, (int) $this->option('max-jobs')));
        $maxSeconds = max(5, min(60, (int) $this->option('max-time')));

        $summary = $processor->processPending($maxJobs, $maxSeconds);

        $this->info(sprintf(
            'Processed %d trend research job(s) (completed=%d, partial=%d, failed=%d, stale_recovered=%d, stale_failed=%d) in %ss.',
            $summary['processed'],
            $summary['completed'],
            $summary['partial'],
            $summary['failed'],
            $summary['stale_recovered'],
            $summary['stale_failed'],
            $summary['duration_seconds'],
        ));

        return self::SUCCESS;
    }
}
