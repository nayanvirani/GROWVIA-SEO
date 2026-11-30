<?php

namespace App\Domain\Publishing;

use RuntimeException;

class PublishingException extends RuntimeException
{
    /** Uncertain: the request may have reached the platform, so it must not be repeated blindly. */
    public function __construct(string $message, public readonly bool $uncertain = false, int $code = 0)
    {
        parent::__construct($message, $code);
    }
}
