<?php

namespace App\Domain\Publishing;

use App\Models\ContentDraft;

/** An account the owner connected. */
interface PublishingPlatform
{
    /** Account label; throws PublishingException when the connection is not usable. */
    public function validateConnection(): string;

    /** Reason this article may not be sent to this platform, or null. */
    public function contentProblem(ContentDraft $draft): ?string;

    /** Whether the owner may publish straight away instead of only creating a draft. */
    public function canPublish(): bool;

    /** @return array{id: string, url: ?string} */
    public function create(ContentDraft $draft, bool $publish): array;

    /** Publish a draft created earlier. @return array{id: string, url: ?string} */
    public function publishExisting(string $externalId, ContentDraft $draft): array;
}
