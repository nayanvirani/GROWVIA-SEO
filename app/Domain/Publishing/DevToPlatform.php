<?php

namespace App\Domain\Publishing;

use App\Models\ContentDraft;
use App\Support\Url;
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

        return str_word_count(strip_tags((string) $draft->body_markdown)) < 400 ? 'DEV requires substantial posts; this article is under 400 words.' : null;
    }

    public function canPublish(): bool
    {
        return true;
    }

    public function publishExisting(string $externalId, ContentDraft $draft): array
    {
        $r = $this->call('put', '/articles/'.rawurlencode($externalId), ['article' => ['published' => true] + $this->organization($draft)]);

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
        ] + $this->organization($draft)]);

        return ['id' => (string) $r->json('id'), 'url' => $publish ? $r->json('url') : 'https://dev.to/dashboard'];
    }

    /**
     * The owner's DEV organization for this website. DEV allows company blogs under the company's
     * organization, so a match on the organization's own website address is used.
     */
    private function organization(ContentDraft $draft): array
    {
        $website = $draft->website;
        $slugs = collect($this->call('get', '/articles/me/all', ['per_page' => 30])->json())->pluck('organization.slug')
            ->push(Str::slug($website->name, '_'), Str::slug($website->name, ''))->filter()->unique();
        foreach ($slugs as $slug) {
            try {
                $org = $this->call('get', '/organizations/'.rawurlencode($slug))->json();
            } catch (PublishingException $e) {
                if ($e->getCode() === 404) {
                    continue;
                }
                throw $e;
            }
            if (! empty($org['url']) && rescue(fn () => Url::host($org['url']), null, false) === $website->normalized_host) {
                return ['organization_id' => $org['id']];
            }
        }

        return [];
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
