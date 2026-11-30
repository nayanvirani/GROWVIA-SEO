<?php

use App\Domain\Automation\DueAutomations;
use App\Models\AutomationRun;
use App\Models\CrawlRun;
use Illuminate\Support\Facades\Schedule;

/*
| Automations run when due (see DueAutomations), not at a clock time: the computer may be off then.
| Each run is recorded in automation_runs; paused ones are skipped.
*/
Schedule::call(fn () => app(DueAutomations::class)->dispatch())->everyFiveMinutes()->name('due-automations')->withoutOverlapping(10);

// Housekeeping: crawls stuck for >2h are marked failed (never resolves issues).
Schedule::call(fn () => CrawlRun::whereIn('status', CrawlRun::ACTIVE_STATUSES)->where('updated_at', '<', now()->subHours(2))
    ->update(['status' => 'failed', 'completed_at' => now(), 'error_summary' => json_encode(['message' => 'Timed out'])]))
    ->hourly()->name('stale-crawl-cleanup');
// Runs cut off by a shutdown are marked failed so they are retried.
Schedule::call(fn () => AutomationRun::where('status', 'running')->where('started_at', '<', now()->subHours(2))
    ->update(['status' => 'failed', 'finished_at' => now(), 'error_message' => 'Interrupted (the computer was probably turned off). It is retried automatically.']))
    ->everyFifteenMinutes()->name('stale-run-cleanup');
Schedule::command('queue:prune-failed --hours=720')->daily();
