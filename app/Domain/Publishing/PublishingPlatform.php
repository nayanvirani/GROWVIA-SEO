<?php

namespace App\Domain\Publishing;

use App\Models\ContentDraft;

/** An account the owner connected. Adapters only create DRAFTS; the owner presses publish on the platform. */
interface PublishingPlatform
{
    /** Account label; throws PublishingException when the connection is not usable. */
    public function validateConnection(): string;

    /** Reason this article may not be sent to this platform, or null. */
    public function contentProblem(ContentDraft $draft): ?string;

    /** @return array{id: string, url: ?string} */
    public function createDraft(ContentDraft $draft): array;
}
