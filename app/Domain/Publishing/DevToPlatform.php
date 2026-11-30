<?php

namespace App\Domain\Publishing;

use App\Models\ContentDraft;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * DEV (dev.to) through its official API, as a draft or published when the owner clicks publish. DEV's terms
 * require substantial posts that are not made primarily for promotion or backlinks. The canonical URL keeps
 * the owner's website as the original, and AI assistance is disclosed.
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

        if (preg_match('/\[(check|your|insert|todo|add)\b[^\]]*\](?!\()/i', (string) $draft->body_markdown)) {
            return 'The article still has [bracket] notes to fill in. Finish those first.';
        }

        return str_word_count(strip_tags((string) $draft->body_markdown)) < 400 ? 'DEV requires substantial posts; this article is under 400 words.' : null;
    }

    public function canPublish(): bool
    {
        return true;
    }

    public function publishExisting(string $externalId): array
    {
        $r = $this->call('put', '/articles/'.rawurlencode($externalId), ['article' => ['published' => true]]);

        return ['id' => $externalId, 'url' => $r->json('url')];
    }

    public function create(ContentDraft $draft, bool $publish): array
    {
        // Links like /pricing only work on the owner's site: make them absolute.
        $body = preg_replace('#\]\(/(?!/)#', ']('.rtrim($draft->website->base_url, '/').'/', (string) $draft->body_markdown);
        $r = $this->call('post', '/articles', ['article' => [
            'title' => Str::limit($draft->title, 125, ''), 'body_markdown' => $body, 'published' => $publish,
            'canonical_url' => $draft->published_url, 'description' => Str::limit((string) $draft->meta_description, 150, ''),
            'tags' => ['shopify', 'ecommerce'], 'ai_disclosure_level' => 'some_ai',
        ]]);

        return ['id' => (string) $r->json('id'), 'url' => $publish ? $r->json('url') : 'https://dev.to/dashboard'];
    }

    private function call(string $method, string $path, array $data = []): Response
    {
        try {
            $r = Http::withHeaders(['api-key' => $this->c['secret'], 'Accept' => 'application/vnd.forem.api-v1+json'])
                ->withUserAgent(config('seo.crawler.user_agent'))->timeout(30)->{$method}('https://dev.to/api'.$path, $data);
        } catch (ConnectionException) {
            throw new PublishingException('DEV did not answer.', uncertain: $method !== 'get');
        }

        return PlatformResponse::ensure($r, 'DEV', $method !== 'get');
    }
}
