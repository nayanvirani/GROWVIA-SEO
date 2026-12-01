<?php

namespace App\Domain\Crawl;

use App\Models\Integration;
use App\Models\Website;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Shopify "Crawler access" (Web Bot Auth): the store owner creates a signature in Shopify admin so their own
 * crawler is recognised instead of rate limited. Stored encrypted, sent only to the website's own host.
 */
class CrawlSignature
{
    private const PROVIDER = 'crawl_signature';

    private const AGENT = '"https://shopify.com"';

    public static function save(Website $website, string $input, string $signature): Carbon
    {
        $input = trim(preg_replace('/^\s*signature-input\s*:\s*/i', '', $input));
        $signature = trim(preg_replace('/^\s*signature\s*:\s*/i', '', $signature));
        $fail = fn (string $field, string $m) => throw ValidationException::withMessages([$field => $m]);

        if (! preg_match('/^[\x20-\x7e]+$/D', $input) || ! preg_match('/^([a-z0-9_*.-]+)=\(.*\).*;\s*expires=(\d{9,11})\b/i', $input, $m)) {
            $fail('signature_input', 'This is not a Signature-Input value. In Shopify, click Copy next to "Signature-Input".');
        }
        if (! preg_match('~^'.preg_quote($m[1], '~').'=:[A-Za-z0-9+/]+=*:$~D', $signature)) {
            $fail('signature', 'This is not the matching Signature value. In Shopify, click Copy next to "Signature".');
        }
        $expires = Carbon::createFromTimestamp((int) $m[2]);
        if ($expires->isPast()) {
            $fail('signature_input', 'This signature has expired. Create a new one in Shopify.');
        }

        Integration::updateOrCreate(
            ['workspace_id' => $website->workspace_id, 'website_id' => $website->id, 'provider' => self::PROVIDER],
            ['status' => 'connected', 'encrypted_credentials' => ['input' => $input, 'signature' => $signature], 'metadata_json' => ['expires_at' => $expires->toIso8601String()]]
        );

        return $expires;
    }

    public static function forget(Website $website): void
    {
        self::row($website)?->delete();
    }

    public static function expiresAt(Website $website): ?Carbon
    {
        $at = self::row($website)?->metadata_json['expires_at'] ?? null;

        return $at ? Carbon::parse($at) : null;
    }

    /** Headers for requests to the website's own host; empty when there is no valid signature. */
    public static function headers(Website $website): array
    {
        $row = self::row($website);
        if (! $row || ! self::expiresAt($website)?->isFuture()) {
            return [];
        }

        return ['Signature-Input' => $row->encrypted_credentials['input'], 'Signature' => $row->encrypted_credentials['signature'], 'Signature-Agent' => self::AGENT];
    }

    private static function row(Website $website): ?Integration
    {
        return Integration::where('workspace_id', $website->workspace_id)->where('website_id', $website->id)->where('provider', self::PROVIDER)->first();
    }
}
