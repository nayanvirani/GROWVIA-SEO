<?php

namespace Tests\Feature;

use App\Domain\Automation\DueAutomations;
use App\Jobs\RunAutomation;
use App\Models\AutomationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DueAutomationsTest extends TestCase
{
    use RefreshDatabase;

    private function ran($website, string $key, string $status, int $hoursAgo): void
    {
        AutomationRun::create(['workspace_id' => $website->workspace_id, 'website_id' => $website->id, 'automation_key' => $key,
            'trigger' => 'schedule', 'status' => $status, 'started_at' => now()->subHours($hoursAgo)]);
    }

    public function test_missed_work_is_caught_up_once_whatever_the_time()
    {
        Queue::fake();
        [, $website] = $this->userWithWebsite();
        $due = app(DueAutomations::class);
        $this->assertSame([], $due->dispatch(), 'nothing is due on a brand new website');

        $this->travel(30)->days(); // computer was off
        $this->assertEqualsCanonicalizing(array_keys(DueAutomations::EVERY), $due->dispatch());
        $this->assertSame([], $due->dispatch(), 'not queued again minutes later');
        Queue::assertPushed(RunAutomation::class, count(DueAutomations::EVERY));
    }

    public function test_intervals_failures_and_owner_choices_are_respected()
    {
        [, $website] = $this->userWithWebsite();
        $this->travel(30)->days();
        $due = app(DueAutomations::class);
        $this->ran($website, 'link_monitor', 'succeeded', 10);
        $this->assertFalse($due->isDue($website, 'link_monitor'));
        $this->ran($website, 'critical_issue_recheck', 'failed', 7);
        $this->assertTrue($due->isDue($website, 'critical_issue_recheck'), 'failures retry after 6 hours');

        $this->ran($website, 'autopilot', 'succeeded', 24 * 8);
        $this->assertTrue($due->isDue($website, 'autopilot'));
        $set = fn (array $s) => tap($website)->update(['settings_json' => $s]);
        $this->assertFalse($due->isDue($set(['crawl_frequency' => 'monthly']), 'autopilot'));
        $this->assertFalse($due->isDue($set(['crawl_frequency' => 'manual']), 'autopilot'));
        $this->assertFalse($due->isDue($set(['paused_automations' => ['autopilot']]), 'autopilot'));
        $this->assertFalse($due->isDue($set(['automation_stopped' => true]), 'autopilot'));
    }

    public function test_autopilot_retries_when_its_crawl_failed()
    {
        [, $website] = $this->userWithWebsite();
        $this->travel(30)->days();
        $this->ran($website, 'autopilot', 'succeeded', 7);
        $this->assertFalse(app(DueAutomations::class)->isDue($website, 'autopilot'));
        $run = $website->crawlRuns()->create(['status' => 'failed', 'trigger' => 'schedule']);
        $this->assertTrue(app(DueAutomations::class)->isDue($website, 'autopilot'), $run->status);
    }

    public function test_a_waiting_duplicate_job_does_not_run_twice()
    {
        [$user, $website] = $this->userWithWebsite();
        $this->travel(2)->days();
        RunAutomation::dispatch($website->id, 'outreach_follow_up');
        RunAutomation::dispatch($website->id, 'outreach_follow_up');
        $this->assertSame(1, AutomationRun::count());
        RunAutomation::dispatch($website->id, 'outreach_follow_up', 'manual');
        $this->assertSame(2, AutomationRun::count());
        $this->actingAs($user)->get(route('automation.index', $website))->assertOk()
            ->assertInertia(fn ($p) => $p->has('automations.0.next_run'));
    }

    public function test_todo_shows_lost_links_and_follow_ups()
    {
        [$user, $website] = $this->userWithWebsite();
        $website->backlinks()->create(['source_url' => 'https://a.com/', 'source_domain' => 'a.com', 'target_url' => 'https://site.test/', 'status' => 'lost', 'provider' => 'test']);
        $p = $website->backlinkProspects()->create(['source_url' => 'https://b.com/', 'source_url_hash' => 'x', 'source_domain' => 'b.com', 'status' => 'contacted']);
        $p->outreachDrafts()->create(['website_id' => $website->id, 'subject' => 's', 'body' => 'b', 'status' => 'draft', 'is_follow_up' => true]);
        $todo = $this->actingAs($user)->get(route('websites.show', $website))->viewData('page')['props']['overview']['todo'];
        $texts = implode('|', array_column($todo, 'text'));
        $this->assertStringContainsString('removed their link', $texts);
        $this->assertStringContainsString('Send 1 follow-up', $texts);
    }
}
