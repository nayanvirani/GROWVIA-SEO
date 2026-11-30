<?php

namespace App\Domain\Publishing;

use App\Models\ContentDraft;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * DEV (dev.to) through its official API. Drafts only: DEV's terms require substantial, on-topic posts that
 * are not made primarily for promotion or backlinks, so a person decides. The canonical URL keeps the
 * owner's website as the original, and AI assistance is disclosed.
 */
class DevToPlatform implements PublishingPlatform
{
    public function __construct(private readonly array $c) {}

    public function validateConnection(): string
    {
        return '@'.$this->call('get', '/users/me')->json('username').' on DEV';
    }

    public function contentProblem(ContentDraft $draft): ?string
    {
        if (! $draft->published_url) {
            return 'Publish it on your own website first and paste its link in the draft, so DEV can credit your site as the original.';
        }

        return str_word_count(strip_tags((string) $draft->body_markdown)) < 400 ? 'DEV requires substantial posts; this article is under 400 words.' : null;
    }

    public function createDraft(ContentDraft $draft): array
    {
        $r = $this->call('post', '/articles', ['article' => [
            'title' => Str::limit($draft->title, 125, ''), 'body_markdown' => (string) $draft->body_markdown, 'published' => false,
            'canonical_url' => $draft->published_url, 'description' => Str::limit((string) $draft->meta_description, 150, ''),
            'tags' => ['shopify', 'ecommerce'], 'ai_disclosure_level' => 'some_ai',
        ]]);

        return ['id' => (string) $r->json('id'), 'url' => 'https://dev.to/dashboard'];
    }

    private function call(string $method, string $path, array $data = []): Response
    {
        try {
            $r = Http::withHeaders(['api-key' => $this->c['secret'], 'Accept' => 'application/vnd.forem.api-v1+json'])
                ->withUserAgent(config('seo.crawler.user_agent'))->timeout(30)->{$method}('https://dev.to/api'.$path, $data);
        } catch (ConnectionException) {
            throw new PublishingException('DEV did not answer.', uncertain: $method === 'post');
        }

        return PlatformResponse::ensure($r, 'DEV', $method === 'post');
    }
}
