<?php

namespace Tests\Feature;

use App\Domain\Crawl\CrawlSignature;
use App\Models\Integration;
use App\Support\Security\SafeFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CrawlAccessTest extends TestCase
{
    use RefreshDatabase;

    private function input(int $expires): string
    {
        return 'sig1=("@authority" "signature-agent");keyid="k";nonce="n";tag="web-bot-auth";created=1700000000;expires='.$expires;
    }

    public function test_signature_is_encrypted_hidden_and_sent_with_the_crawl()
    {
        [$user, $website] = $this->userWithWebsite();
        $this->fakeCrawler([$this->crawledPage('/')]);
        $input = $this->input(now()->addMonths(2)->timestamp);
        $this->actingAs($user)->put(route('websites.crawl-access.save', $website),
            ['signature_input' => "Signature-Input: $input", 'signature' => 'sig1=:c2VjcmV0U2ln:'])->assertSessionHasNoErrors();

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/internal/v1/crawls') && (array) $r['site_headers'] === [
            'Signature-Input' => $input, 'Signature' => 'sig1=:c2VjcmV0U2ln:', 'Signature-Agent' => '"https://shopify.com"']);
        $this->assertStringNotContainsString('c2VjcmV0U2ln', DB::table('integrations')->value('encrypted_credentials'));
        $this->assertStringNotContainsString('c2VjcmV0U2ln', $this->actingAs($user)->get(route('websites.settings', $website))->assertOk()->getContent());

        $this->travel(3)->months();
        $this->assertSame([], CrawlSignature::headers($website), 'expired signatures are not sent');
        $this->actingAs($user)->delete(route('websites.crawl-access.remove', $website));
        $this->assertSame(0, Integration::count());
    }

    public function test_wrong_expired_or_injected_values_are_refused()
    {
        [$user, $website] = $this->userWithWebsite();
        $good = $this->input(now()->addMonth()->timestamp);
        foreach ([['nonsense', 'sig1=:abcd:'], [$this->input(now()->subDay()->timestamp), 'sig1=:abcd:'], [$good, 'other'], [$good, 'sig2=:abcd:'], [$good."\r\nX: y", 'sig1=:abcd:']] as [$i, $s]) {
            $this->actingAs($user)->withoutMiddleware(ThrottleRequests::class)
                ->put(route('websites.crawl-access.save', $website), ['signature_input' => $i, 'signature' => $s])->assertSessionHasErrors();
        }
        $this->assertSame(0, Integration::count());
    }

    public function test_headers_do_not_follow_a_redirect_to_another_host()
    {
        Http::fake(['site.test/*' => Http::response('', 302, ['Location' => 'https://evil.test/x']), '*' => Http::response('<p>x</p>', 200, ['Content-Type' => 'text/html'])]);
        SafeFetcher::get('https://site.test/a', respectRobots: false, ownSiteHeaders: ['Signature' => 's']);
        Http::assertSent(fn ($r) => $r->url() === 'https://site.test/a' && $r->hasHeader('Signature'));
        Http::assertSent(fn ($r) => $r->url() === 'https://evil.test/x' && ! $r->hasHeader('Signature'));
    }

    public function test_todo_explains_a_rate_limited_store()
    {
        [$user, $website] = $this->userWithWebsite();
        $website->crawlRuns()->create(['status' => 'partial', 'trigger' => 'manual', 'max_pages' => 10, 'max_depth' => 2,
            'error_summary' => [['url' => 'x', 'error' => 'site.test is limiting automated visits (HTTP 429); stopped']]]);
        $todo = $this->actingAs($user)->get(route('websites.show', $website))->viewData('page')['props']['overview']['todo'];
        $this->assertContains('Allow this app to read your website', array_column($todo, 'text'));
    }
}
