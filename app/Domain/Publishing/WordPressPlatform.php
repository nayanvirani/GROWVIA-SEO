<?php

namespace App\Domain\Publishing;

use App\Models\ContentDraft;
use App\Support\Security\HostGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Self-hosted WordPress through the REST API with an application password (drafts only). */
class WordPressPlatform implements PublishingPlatform
{
    public function __construct(private readonly array $c) {}

    public function validateConnection(): string
    {
        $r = $this->call('get', '/wp-json/wp/v2/users/me', ['context' => 'edit']);
        if (! ($r->json('capabilities.edit_posts') ?? false)) {
            throw new PublishingException('This WordPress user is not allowed to create posts.');
        }

        return (string) $r->json('name').' on '.parse_url($this->c['site_url'], PHP_URL_HOST);
    }

    public function contentProblem(ContentDraft $draft): ?string
    {
        return null;
    }

    public function canPublish(): bool
    {
        return false;
    }

    public function publishExisting(string $externalId, ContentDraft $draft): array
    {
        throw new PublishingException('WordPress articles are sent as drafts only.');
    }

    public function create(ContentDraft $draft, bool $publish): array
    {
        $body = Str::markdown((string) $draft->body_markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
        $r = $this->call('post', '/wp-json/wp/v2/posts', [
            'title' => $draft->title, 'content' => $body, 'excerpt' => (string) $draft->meta_description, 'slug' => (string) $draft->slug_suggestion, 'status' => 'draft',
        ]);

        return ['id' => (string) $r->json('id'), 'url' => rtrim($this->c['site_url'], '/').'/wp-admin/post.php?post='.$r->json('id').'&action=edit'];
    }

    private function call(string $method, string $path, array $data = []): Response
    {
        $base = rtrim($this->c['site_url'], '/');
        if (! str_starts_with($base, 'https://') || ! HostGuard::isAllowedUrl($base, resolve: ! app()->runningUnitTests())) {
            throw new PublishingException('The WordPress address must be a public https:// site.');
        }
        try {
            $r = Http::withBasicAuth($this->c['username'], $this->c['secret'])->acceptJson()->timeout(30)
                ->withOptions(['allow_redirects' => false])->{$method}($base.$path, $data);
        } catch (ConnectionException) {
            throw new PublishingException('WordPress did not answer.', uncertain: $method === 'post');
        }

        return PlatformResponse::ensure($r, 'WordPress', $method === 'post');
    }
}
