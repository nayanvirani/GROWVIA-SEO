<?php

namespace App\Domain\Publishing;

use Illuminate\Http\Client\Response;

final class PlatformResponse
{
    public static function ensure(Response $r, string $name, bool $write): Response
    {
        if ($r->successful() && is_array($r->json())) {
            return $r;
        }
        throw new PublishingException(match (true) {
            in_array($r->status(), [401, 403], true) => "{$name} refused the login or the account lacks permission. Reconnect it.",
            $r->status() === 429 => "{$name} asked to slow down. Try again later.",
            default => "{$name} answered HTTP {$r->status()}.",
        }, uncertain: $write && ($r->status() >= 500 || $r->successful()), code: $r->status());
    }
}
