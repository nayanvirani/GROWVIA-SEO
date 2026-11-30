<?php

namespace App\Domain\Automation;

use App\Jobs\RunAutomation;
use App\Models\Website;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Runs automations when they are due instead of at a fixed clock time. The app lives on a personal
 * computer that is often off, and a missed clock time would silently skip the work.
 */
class DueAutomations
{
    /** Hours between runs. Slightly under a day/week so the moment does not drift later each time. */
    public const EVERY = [
        'autopilot' => 24 * 7 - 4,
        'critical_issue_recheck' => 20,
        'link_monitor' => 20,
        'outreach_follow_up' => 20,
        'weekly_digest' => 24 * 7 - 4,
        'stale_draft_reminder' => 24 * 7 - 4,
    ];

    private const RETRY_FAILED_HOURS = 6;

    public function __construct(private readonly AutomationRunner $runner) {}

    /** When this automation runs next on its own; null when it does not. */
    public function nextAt(Website $website, string $key): ?Carbon
    {
        if (! isset(self::EVERY[$key]) || $website->automationStopped() || $this->runner->paused($website, $key)) {
            return null;
        }
        $hours = self::EVERY[$key];
        if ($key === 'autopilot') {
            if (! $website->setting('autopilot') || $website->setting('crawl_frequency') === 'manual') {
                return null;
            }
            $hours = $website->setting('crawl_frequency') === 'monthly' ? 24 * 30 - 4 : $hours;
        }

        $last = $website->automationRuns()->where('automation_key', $key)->latest('started_at')->first();
        if (! $last) {
            return $website->created_at->copy()->addHours($hours);
        }
        // Autopilot itself only queues the crawl, so its result is the crawl's result.
        $failed = $last->status === 'failed' || ($key === 'autopilot' && $website->crawlRuns()
            ->where('created_at', '>=', $last->started_at)->latest()->value('status') === 'failed');

        return $last->started_at->copy()->addHours($failed ? min(self::RETRY_FAILED_HOURS, $hours) : $hours);
    }

    public function isDue(Website $website, string $key): bool
    {
        return (bool) $this->nextAt($website, $key)?->isPast();
    }

    /** Queue everything that is due. @return list<string> */
    public function dispatch(): array
    {
        $queued = [];
        $online = null;
        foreach (Website::where('status', '!=', 'archived')->get() as $website) {
            foreach (array_keys(self::EVERY) as $key) {
                if (! $this->isDue($website, $key)) {
                    continue;
                }
                if (! ($online ??= $this->online())) {
                    return $queued; // try again in a few minutes; a run without internet would report false problems
                }
                // Queued once per hour at most, even when the worker is busy or off.
                if (Cache::add("automation-due:{$website->id}:{$key}", 1, now()->addHour())) {
                    RunAutomation::dispatch($website->id, $key);
                    $queued[] = $key;
                }
            }
        }

        return $queued;
    }

    protected function online(): bool
    {
        if (app()->runningUnitTests()) {
            return true;
        }
        foreach (['1.1.1.1', '8.8.8.8'] as $ip) {
            if ($socket = @fsockopen($ip, 53, timeout: 3)) {
                fclose($socket);

                return true;
            }
        }

        return false;
    }
}
