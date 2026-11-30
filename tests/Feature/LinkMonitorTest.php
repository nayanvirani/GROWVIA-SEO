<?php

namespace Tests\Feature;

use App\Domain\Automation\Automations;
use App\Domain\Backlink\BacklinkService;
use App\Domain\Backlink\LinkMonitor;
use App\Domain\Backlink\ListingKit;
use App\Domain\Backlink\OutreachPolicy;
use App\Jobs\DraftOutreach;
use App\Models\Backlink;
use App\Models\BacklinkCheck;
use App\Models\OutreachDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LinkMonitorTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = 'https://blog.example.com/tools';

    private function page(string $html, int $status = 200, string $robots = ''): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/robots.txt' => Http::response($robots, 200, ['Content-Type' => 'text/plain']),
            '*' => Http::response($html, $status, ['Content-Type' => 'text/html'])]);
    }

    private function link($website): Backlink
    {
        return Backlink::recordSeen($website, self::PAGE, 'https://site.test/', ['provider' => 'test']);
    }

    private function prospect($website, string $url = self::PAGE)
    {
        return app(BacklinkService::class)->upsertProspect($website, ['source_url' => $url, 'page_title' => 'Best tools'], 'csv');
    }

    public function test_a_link_is_lost_only_after_two_checks_a_day_apart_and_can_come_back()
    {
        [$user, $website] = $this->userWithWebsite();
        $link = $this->link($website);
        $firstSeen = $link->fresh()->first_seen_at;
        $listing = $website->listings()->create(['platform' => 'g2', 'status' => 'live', 'listing_url' => self::PAGE]);
        $monitor = app(LinkMonitor::class);

        $this->page('<a href="https://other.test">x</a>');
        $this->assertSame('missing', $monitor->check($link));
        $this->assertSame('checking', $link->fresh()->status);
        $monitor->check($link->fresh());
        $this->assertSame('checking', $link->fresh()->status, 'a second check minutes later is not enough');

        $this->travel(21)->hours();
        $monitor->run($website);
        $this->assertSame('lost', $link->fresh()->status);
        $this->assertSame('submitted', $listing->fresh()->status);
        $this->assertSame(1, $user->notifications()->count());

        $this->page('<a rel="nofollow" href="//site.test/pricing">Growvia</a>');
        $this->travel(8)->days();
        $monitor->run($website);
        $link = $link->fresh();
        $this->assertSame(['active', null, 'nofollow'], [$link->status, $link->missing_since, $link->rel_attributes]);
        $this->assertEquals($firstSeen, $link->first_seen_at);
        $this->assertSame(4, BacklinkCheck::count(), 'every check is kept');
    }

    public function test_blocked_and_broken_pages_do_not_change_the_link()
    {
        [, $website] = $this->userWithWebsite();
        $link = $this->link($website);
        foreach ([[403, '', 'blocked'], [500, '', 'inaccessible'], [200, "User-agent: *\nDisallow: /", 'blocked']] as [$status, $robots, $expected]) {
            cache()->flush();
            $this->page('<p>no</p>', $status, $robots);
            $this->assertSame($expected, app(LinkMonitor::class)->check($link));
            $this->assertSame('active', $link->fresh()->status);
        }
    }

    public function test_a_block_page_does_not_downgrade_a_live_listing()
    {
        [, $website] = $this->userWithWebsite();
        $row = $website->listings()->create(['platform' => 'g2', 'status' => 'live', 'listing_url' => self::PAGE]);
        $this->page('<p>Forbidden</p>', 403);
        $this->assertSame('live', app(ListingKit::class)->verify($row)->status);
    }

    public function test_a_contacted_site_that_links_is_marked_placed()
    {
        [, $website] = $this->userWithWebsite();
        $p = $this->prospect($website);
        $p->update(['status' => 'contacted']);
        $this->page('<a href="https://site.test/">Growvia</a>');
        $this->assertSame(1, app(LinkMonitor::class)->run($website)['new_links']);
        $this->assertSame('placed', $p->fresh()->status);
        $this->assertSame(1, $website->backlinks()->count());
    }

    public function test_do_not_contact_and_domain_quiet_period()
    {
        [$user, $website] = $this->userWithWebsite();
        $a = $this->prospect($website);
        $b = $this->prospect($website, 'https://blog.example.com/other');
        $a->outreachDrafts()->create(['website_id' => $website->id, 'subject' => 's', 'body' => 'b', 'status' => 'sent', 'sent_at' => now()]);
        $this->assertNull(OutreachPolicy::blockReason($a));
        $this->assertStringContainsString('already contacted', OutreachPolicy::blockReason($b));
        $second = $b->outreachDrafts()->create(['website_id' => $website->id, 'subject' => 's', 'body' => 'b', 'status' => 'draft']);
        $this->actingAs($user)->patch(route('backlinks.outreach.update', [$website, $second]), ['status' => 'approved'])->assertSessionHas('error');

        $this->actingAs($user)->post(route('suppressions.store', $website), ['domain' => 'https://Example.com/x'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $b->fresh()->status);
        $this->assertSame('discarded', $second->fresh()->status);
        $this->assertNull($this->prospect($website, 'https://blog.example.com/third'));
        $this->assertNotNull($this->prospect($website, 'https://notexample.com/third'));
        $this->expectException(ValidationException::class);
        app(BacklinkService::class)->outreachDraft($b->fresh());
    }

    public function test_one_follow_up_is_drafted_after_a_week_and_never_sent()
    {
        [, $website] = $this->userWithWebsite();
        $p = $this->prospect($website);
        $p->update(['status' => 'contacted']);
        $p->outreachDrafts()->create(['website_id' => $website->id, 'subject' => 'Hello', 'body' => 'b', 'status' => 'sent', 'sent_at' => now()->subDays(8)]);
        foreach ([1, 2] as $_) {
            app(Automations::class)->execute($website, 'outreach_follow_up');
        }
        $f = OutreachDraft::where('is_follow_up', true)->get();
        $this->assertCount(1, $f);
        $this->assertSame(['draft', null], [$f[0]->status, $f[0]->sent_at]);
    }

    public function test_global_stop_blocks_automations_crawls_and_outreach_drafts()
    {
        [$user, $website] = $this->userWithWebsite();
        $p = $this->prospect($website);
        $this->actingAs($user)->post(route('automation.stop', $website), ['stopped' => true]);
        $this->assertNull(app(Automations::class)->execute($website, 'link_monitor', 'manual'));
        DraftOutreach::dispatch($p->id);
        $this->assertSame(0, OutreachDraft::count());
        $this->actingAs($user)->post(route('audit.crawl', $website))->assertSessionHasErrors('crawl');
        $this->actingAs($user)->post(route('automation.stop', $website), ['stopped' => false]);
        $this->assertFalse($website->fresh()->automationStopped());
    }

    public function test_tracker_page_export_and_isolation()
    {
        [$user, $website] = $this->userWithWebsite();
        $link = $this->link($website);
        $this->actingAs($user)->get(route('links.index', $website))->assertInertia(fn ($p) => $p->component('links/Index')->where('stats.live', 1)->has('links', 1));
        $this->assertStringContainsString(self::PAGE, $this->actingAs($user)->get(route('links.export', $website))->getContent());
        [$other, $theirs] = $this->userWithWebsite();
        $this->assertContains($this->actingAs($other)->post(route('links.recheck', [$website, $link]))->status(), [403, 404]);
        $this->assertContains($this->actingAs($other)->post(route('links.recheck', [$theirs, $link]))->status(), [403, 404]);
    }
}
