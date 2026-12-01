<?php

namespace App\Console\Commands;

use App\Models\BrandTrendPreference;
use App\Services\TrendResearchService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ScheduleTrendResearch extends Command
{
    protected $signature = 'trends:schedule';

    protected $description = 'Queue research for brands with an enabled trend schedule';

    public function handle(TrendResearchService $research): int
    {
        $queued = 0;
        $graceMinutes = max(0, (int) config('services.trends.schedule_grace_minutes', 120));
        $preferences = BrandTrendPreference::query()
            ->whereIn('research_frequency', ['daily', 'weekly'])
            ->whereNotNull('research_time')
            ->with(['brand.user'])
            ->get();

        foreach ($preferences as $preference) {
            if (! $preference->brand || ! $preference->brand->user) {
                continue;
            }

            $timePart = substr((string) $preference->research_time, 0, 5);
            if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $timePart)) {
                continue;
            }

            [$hour, $minute] = array_map('intval', explode(':', $timePart));

            try {
                $timezone = $preference->timezone ?: 'UTC';
                $localNow = now($timezone);
            } catch (Throwable) {
                $localNow = now('UTC');
            }

            if ($preference->research_frequency === 'daily') {
                $scheduledAt = $localNow->copy()->setTime($hour, $minute, 0);
                if ($scheduledAt->gt($localNow)) {
                    $scheduledAt->subDay();
                }
            } else {
                $scheduledAt = $localNow->copy()
                    ->startOfWeek(CarbonInterface::MONDAY)
                    ->setTime($hour, $minute, 0);
                if ($scheduledAt->gt($localNow)) {
                    $scheduledAt->subWeek();
                }
            }

            $latenessMinutes = (int) $scheduledAt->diffInMinutes($localNow);
            if ($latenessMinutes > $graceMinutes) {
                continue;
            }

            $windowId = "{$preference->brand_id}:{$preference->research_frequency}:{$scheduledAt->format('Y-m-d_H:i')}";
            $cacheKey = "trend-schedule:{$windowId}";
            $ttl = $preference->research_frequency === 'daily' ? 86400 : 691200;
            if (! Cache::add($cacheKey, true, $ttl)) {
                continue;
            }

            try {
                [$job, $created] = $research->start(
                    $preference->brand,
                    $preference->brand->user,
                    [
                        'days' => 30,
                        'categories' => $preference->categories ?? [],
                        'geographic_market' => $preference->geographic_market,
                        'sources' => $preference->preferred_sources ?? [],
                        'trigger' => 'schedule',
                        'schedule_window' => $windowId,
                    ],
                );
                $queued += (int) $created;
                $this->info("Brand {$preference->brand_id}: research {$job->status}.");
            } catch (Throwable $exception) {
                Cache::forget($cacheKey);
                $this->warn("Brand {$preference->brand_id}: research was not queued: ".mb_substr($exception->getMessage(), 0, 300));
            }
        }

        $this->info("Queued {$queued} scheduled trend research job(s).");

        return self::SUCCESS;
    }
}
