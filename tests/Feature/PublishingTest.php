<?php

namespace Tests\Feature;

use App\Domain\Content\LeftoverNotes;
use App\Domain\Publishing\PublishingService;
use App\Jobs\SendSubmission;
use App\Models\Integration;
use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublishingTest extends TestCase
{
    use RefreshDatabase;

    private function connectWordPress($user, $website, array $posts): void
    {
        $seq = Http::sequence();
        foreach ($posts as [$body, $status]) {
            $seq->push($body, $status);
        }
        Http::fake(['blog.example.com/wp-json/wp/v2/users/me?context=edit' => Http::response(['name' => 'Me', 'capabilities' => ['edit_posts' => true]]),
            'blog.example.com/wp-json/wp/v2/posts' => $seq]);
        $this->actingAs($user)->put(route('publishing.connect', [$website, 'wordpress']),
            ['site_url' => 'https://blog.example.com', 'username' => 'me', 'secret' => 'app-pass-1'])->assertSessionHasNoErrors();
    }

    private function draft($website, array $extra = [])
    {
        return $website->drafts()->create($extra + ['type' => 'blog_post', 'title' => 'Bundles', 'slug_suggestion' => 'bundles',
            'body_markdown' => "## Hi\n\n<script>alert(1)</script>\n\n[x](javascript:alert(1))", 'status' => 'approved_for_export']);
    }

    public function test_wordpress_receives_one_safe_draft_and_never_a_duplicate()
    {
        [$user, $website] = $this->userWithWebsite();
        $this->connectWordPress($user, $website, [[['id' => 7], 201]]);
        $draft = $this->draft($website);
        $url = route('publishing.submit', [$website, $draft]);
        $this->actingAs($user)->post($url, ['platform' => 'wordpress'])->assertSessionHasNoErrors();
        $this->assertSame(['draft', '7'], [Submission::first()->status, Submission::first()->external_id]);
        $this->actingAs($user)->post($url, ['platform' => 'wordpress'])->assertSessionHasErrors('platform');
        SendSubmission::dispatch(Submission::first()->id);

        $posts = Http::recorded(fn ($r) => $r->method() === 'POST');
        $this->assertCount(1, $posts);
        $sent = $posts->first()[0];
        $this->assertSame('draft', $sent['status']);
        $this->assertStringNotContainsString('<script', $sent['content']);
        $this->assertStringNotContainsString('href="javascript:', $sent['content']);
    }

    public function test_secrets_are_encrypted_and_never_reach_the_browser()
    {
        [$user, $website] = $this->userWithWebsite();
        $this->connectWordPress($user, $website, []);
        $this->assertStringNotContainsString('app-pass-1', DB::table('integrations')->value('encrypted_credentials'));
        $this->assertStringNotContainsString('app-pass-1', $this->actingAs($user)->get(route('publishing.index', $website))->assertOk()->getContent());
        $this->actingAs($user)->delete(route('publishing.disconnect', [$website, 'wordpress']));
        $this->assertSame(0, Integration::count());
    }

    public function test_uncertain_result_is_not_repeated_until_the_owner_confirms()
    {
        [$user, $website] = $this->userWithWebsite();
        $this->connectWordPress($user, $website, [['', 502], [['id' => 9], 201]]);
        $draft = $this->draft($website);
        $url = route('publishing.submit', [$website, $draft]);
        $this->actingAs($user)->post($url, ['platform' => 'wordpress']);
        $this->assertSame('needs_action', Submission::first()->status);
        $this->actingAs($user)->post($url, ['platform' => 'wordpress'])->assertSessionHasErrors('platform');
        $this->actingAs($user)->post(route('publishing.not-sent', [$website, Submission::first()]));
        $this->actingAs($user)->post($url, ['platform' => 'wordpress'])->assertSessionHasNoErrors();
        $this->assertSame(['draft', null], [Submission::first()->status, Submission::first()->error]);
    }

    public function test_unapproved_stopped_or_unsafe_is_refused()
    {
        [$user, $website] = $this->userWithWebsite();
        foreach (['http://blog.example.com', 'https://127.0.0.1', 'https://localhost'] as $bad) {
            $this->actingAs($user)->put(route('publishing.connect', [$website, 'wordpress']),
                ['site_url' => $bad, 'username' => 'a', 'secret' => 'b'])->assertSessionHasErrors();
        }
        $this->connectWordPress($user, $website, []);
        $this->actingAs($user)->post(route('publishing.submit', [$website, $this->draft($website, ['status' => 'human_edit'])]), ['platform' => 'wordpress'])->assertSessionHasErrors('platform');
        $draft = $this->draft($website);
        $this->actingAs($user)->post(route('automation.stop', $website), ['stopped' => true]);
        $this->actingAs($user)->post(route('publishing.submit', [$website, $draft]), ['platform' => 'wordpress'])->assertSessionHasErrors('platform');
        $this->assertSame(0, Submission::count());
    }

    public function test_dev_needs_the_original_first_and_stays_a_disclosed_draft()
    {
        [$user, $website] = $this->userWithWebsite();
        Http::fake(['dev.to/api/users/me' => Http::response(['username' => 'me']), 'dev.to/api/articles/me/all*' => Http::response([]), 'dev.to/api/organizations/*' => Http::response(['error' => 'x'], 404), 'dev.to/api/articles' => Http::response(['id' => 3], 201)]);
        app(PublishingService::class)->connect($website, 'devto', ['secret' => 'k']);
        $draft = $this->draft($website, ['body_markdown' => str_repeat('useful words ', 250)]);
        $url = route('publishing.submit', [$website, $draft]);
        $this->actingAs($user)->post($url, ['platform' => 'devto'])->assertSessionHasErrors('platform');
        $draft->update(['published_url' => 'https://site.test/blog/bundles']);
        $this->actingAs($user)->post($url, ['platform' => 'devto'])->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['article']['published'] === false
            && $r['article']['canonical_url'] === 'https://site.test/blog/bundles' && $r['article']['ai_disclosure_level'] === 'some_ai');
    }

    private function dev($website, array $fakes): array
    {
        Http::fake(['dev.to/api/users/me' => Http::response(['username' => 'me']), 'dev.to/api/articles/me/all*' => Http::response([]),
            'dev.to/api/organizations/*' => Http::response(['id' => 55, 'url' => 'https://site.test/'])] + $fakes);
        app(PublishingService::class)->connect($website, 'devto', ['secret' => 'k']);
        $draft = $this->draft($website, ['body_markdown' => str_repeat('useful words ', 250).'[pricing](/pricing)', 'published_url' => 'https://site.test/blog/x']);

        return [$draft, route('publishing.submit', [$website, $draft])];
    }

    public function test_dev_can_publish_directly_once()
    {
        [$user, $website] = $this->userWithWebsite();
        [, $url] = $this->dev($website, ['dev.to/api/articles' => Http::response(['id' => 3, 'url' => 'https://dev.to/me/x'], 201)]);
        $this->actingAs($user)->post($url, ['platform' => 'devto', 'publish' => true])->assertSessionHasNoErrors();
        $this->assertSame(['published', 'https://dev.to/me/x'], [Submission::first()->status, Submission::first()->external_url]);
        $this->actingAs($user)->post($url, ['platform' => 'devto', 'publish' => true])->assertSessionHasErrors('platform');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['article']['published'] === true && $r['article']['organization_id'] === 55
            && str_contains($r['article']['body_markdown'], '(https://site.test/pricing)'));
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() !== 'GET'));
    }

    public function test_an_existing_dev_draft_is_published_not_duplicated()
    {
        [$user, $website] = $this->userWithWebsite();
        [$draft, $url] = $this->dev($website, ['dev.to/api/articles' => Http::response(['id' => 3], 201),
            'dev.to/api/articles/3' => Http::sequence()->push('', 500)->push(['id' => 3, 'url' => 'https://dev.to/me/x'])]);
        $this->actingAs($user)->post($url, ['platform' => 'devto']);
        $this->assertSame('draft', Submission::first()->status);
        $this->actingAs($user)->post($url, ['platform' => 'devto', 'publish' => true]);
        $this->assertSame('needs_action', Submission::first()->status);
        $this->actingAs($user)->post(route('publishing.not-sent', [$website, Submission::first()]));
        $this->actingAs($user)->post($url, ['platform' => 'devto'])->assertSessionHasErrors('platform');
        $this->actingAs($user)->post($url, ['platform' => 'devto', 'publish' => true])->assertSessionHasNoErrors();
        $this->assertSame('published', Submission::first()->status);
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() === 'POST'));
        $this->assertCount(2, Http::recorded(fn ($r) => $r->method() === 'PUT' && $r['article'] === ['published' => true, 'organization_id' => 55]));
    }

    public function test_deleted_dev_draft_and_unfinished_notes_are_handled()
    {
        [$user, $website] = $this->userWithWebsite();
        [$draft, $url] = $this->dev($website, ['dev.to/api/articles' => Http::response(['id' => 3], 201), 'dev.to/api/articles/3' => Http::response(['error' => 'x'], 404)]);
        $this->actingAs($user)->post($url, ['platform' => 'devto']);
        $this->actingAs($user)->post($url, ['platform' => 'devto', 'publish' => true]);
        $this->assertSame(['failed', null], [Submission::first()->status, Submission::first()->external_id]);
        $draft->update(['body_markdown' => $draft->body_markdown.' [Human Review Required: insert price]']);
        $this->actingAs($user)->post($url, ['platform' => 'devto', 'publish' => true])->assertSessionHasErrors('platform');
    }

    public function test_leftover_notes_are_found_and_whole_note_paragraphs_removed()
    {
        $note = '> *[Human Review Required: Insert verified features from https://site.test/]*';
        $editorial = '*Editorial Note: Verify feature sets against approved documentation.*';
        $md = "Intro with [a link](https://x.test) and - [x] done.\n\n{$note}\n\nKeep this [check price].\n\n{$editorial}";
        $this->assertCount(0, LeftoverNotes::find("See [a link](https://x.test), ![img](a.png), [1], [^2] and `arr[index]`.\n- [x] done"));
        $clean = LeftoverNotes::strip($md);
        $this->assertSame("Intro with [a link](https://x.test) and - [x] done.\n\nKeep this [check price].", $clean);
        $this->assertSame(['[check price]'], LeftoverNotes::find($clean));

        [$user, $website] = $this->userWithWebsite();
        $draft = $this->draft($website, ['status' => 'human_edit', 'body_markdown' => $note]);
        $this->actingAs($user)->post(route('content.drafts.approve', [$website, $draft]))->assertSessionHasErrors('draft');
    }
}
