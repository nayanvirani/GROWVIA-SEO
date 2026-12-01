<?php

namespace Tests\Feature;

use App\Domain\Content\PageText;
use App\Models\Recommendation;
use App\Models\WebsitePage;
use App\Support\Url;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RecommendationContentTest extends TestCase
{
    use RefreshDatabase;

    private function rec($website, string $type = 'add_section'): Recommendation
    {
        $url = 'https://site.test/features/gifts';
        $page = WebsitePage::create(['website_id' => $website->id, 'canonical_url' => $url, 'url_hash' => Url::hash($url), 'status_code' => 200,
            'title' => 'Gifts', 'headings_json' => ['h2' => ['How it works', 'Questions']], 'text_excerpt' => 'MENU ONLY', 'depth' => 1]);

        return Recommendation::create(['website_id' => $website->id, 'fingerprint' => 'f', 'type' => $type, 'title' => 'Add a section', 'why' => 'w', 'page_id' => $page->id,
            'proposal_json' => ['ai' => ['heading' => 'Shipping bar', 'outline' => ['What it is', 'The code']]]]);
    }

    private function fake(array|string $answer, int $status = 200): void
    {
        Http::fake(['*/robots.txt' => Http::response('', 404),
            'site.test/*' => Http::response('<body><header><nav>MENU</nav></header><main><h1>Gifts</h1><p>'.str_repeat('Real page words here. ', 20).'</p></main></body>', 200, ['Content-Type' => 'text/html']),
            'api.groq.com/*' => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => json_encode($answer)]]]], $status)]);
    }

    public function test_button_writes_every_supported_section_from_the_real_page()
    {
        [$user, $website] = $this->userWithWebsite();
        $rec = $this->rec($website);
        $this->actingAs($user)->patch(route('providers.update', 'ai'), ['preset' => 'groq', 'api_key' => 'k', 'model' => 'm']);
        $this->fake(['heading' => 'A shipping bar', 'intro' => 'Intro.', 'sections' => [
            ['heading' => 'What it is', 'paragraphs' => ['Text.'], 'bullets' => ['One']], ['heading' => 'Empty', 'paragraphs' => []], 'bad'],
            'faq' => [['question' => 'Q?', 'answer' => 'A.'], ['question' => 'No answer?']], 'skipped' => [['heading' => 'The code', 'missing' => 'No code on the page']]]);

        $this->actingAs($user)->post(route('recommendations.write', [$website, $rec]))->assertSessionHas('success');
        $c = $rec->fresh()->content_json;
        $this->assertSame('ready', $c['status']);
        $this->assertCount(1, $c['sections']);
        $this->assertCount(1, $c['faq']);
        $this->assertSame('The code', $c['skipped'][0]['heading']);
        $this->assertStringContainsString('"How it works"', $c['placement']['text']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'groq') && str_contains($r->body(), 'Real page words') && ! str_contains($r->body(), 'MENU') && str_contains($r->body(), 'The code'));
    }

    public function test_failure_is_explained_and_keeps_the_earlier_text()
    {
        [$user, $website] = $this->userWithWebsite();
        $rec = $this->rec($website);
        $rec->update(['content_json' => ['status' => 'ready', 'heading' => 'Old', 'sections' => [['heading' => 'x', 'paragraphs' => ['y'], 'bullets' => []]]]]);
        $this->actingAs($user)->patch(route('providers.update', 'ai'), ['preset' => 'groq', 'api_key' => 'k', 'model' => 'm']);
        $this->fake(['heading' => 'H', 'sections' => ['nothing usable']]);
        try {
            $this->actingAs($user)->post(route('recommendations.write', [$website, $rec]));
        } catch (\Throwable) {
        }
        $c = $rec->fresh()->content_json;
        $this->assertSame(['failed', 'Old'], [$c['status'], $c['heading']]);
        $this->assertStringContainsString('no section it could write', $c['error']);
    }

    public function test_new_posts_and_other_workspaces_are_refused()
    {
        [$user, $website] = $this->userWithWebsite();
        $rec = $this->rec($website, 'new_post');
        $this->actingAs($user)->post(route('recommendations.write', [$website, $rec]))->assertNotFound();
        [$other] = $this->userWithWebsite();
        $this->assertContains($this->actingAs($other)->post(route('recommendations.write', [$website, $rec]))->status(), [403, 404]);
    }

    public function test_page_text_ignores_menus_and_footers()
    {
        $t = PageText::extract('<body><header><a>Menu</a></header><main><section><header><h1>Title</h1></header><p>One</p><p>Two</p></section><script>x()</script></main><footer>Foot</footer></body>');
        $this->assertStringNotContainsString('Menu', $t);
        $this->assertStringNotContainsString('Foot', $t);
        $this->assertStringNotContainsString('x()', $t);
        $this->assertMatchesRegularExpression('/## Title\s+One\s+Two/', $t);
    }

    public function test_unsupported_claims_are_removed_by_a_second_check()
    {
        [$user, $website] = $this->userWithWebsite();
        $rec = $this->rec($website);
        $this->actingAs($user)->patch(route('providers.update', 'ai'), ['preset' => 'groq', 'api_key' => 'k', 'model' => 'm']);
        $reply = fn ($d) => Http::response(['model' => 'm', 'choices' => [['message' => ['content' => json_encode($d)]]]]);
        Http::fake(['api.groq.com/*' => Http::sequence()
            ->pushResponse($reply(['heading' => 'H', 'intro' => 'True intro.', 'sections' => [['heading' => 'S', 'paragraphs' => ['Good one. Invented one.'], 'bullets' => ['Made up', 'Fine']]],
                'faq' => [['question' => 'Any theme?', 'answer' => 'Yes.']]]))
            ->pushResponse($reply(['checked' => true, 'unsupported' => [['line' => 3, 'why' => 'x'], ['line' => 4, 'why' => 'x'], ['line' => 6, 'why' => 'x'], ['line' => 99]]]))]);
        $this->actingAs($user)->post(route('recommendations.write', [$website, $rec]));
        $c = $rec->fresh()->content_json;
        $this->assertSame([['heading' => 'S', 'paragraphs' => ['Good one.'], 'bullets' => ['Fine']]], $c['sections']);
        $this->assertSame([], $c['faq']);
        $this->assertTrue($c['fact_checked']);
        $this->assertCount(3, $c['removed']);
    }
}
