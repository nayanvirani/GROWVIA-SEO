<?php

namespace App\Domain\Backlink;

use App\Models\BacklinkProspect;
use App\Models\OutreachDraft;
use App\Models\Website;
use App\Support\Url;

/** Who may be contacted: never a do-not-contact domain, and one conversation per domain at a time. */
class OutreachPolicy
{
    public const DOMAIN_QUIET_DAYS = 60;

    public const FOLLOW_UP_DAYS = 7;

    public static function suppressed(Website $website, string $domain): bool
    {
        $domain = strtolower($domain);

        return $website->suppressions()->pluck('domain')->contains(fn ($d) => $domain === $d || str_ends_with($domain, '.'.$d));
    }

    /** Reason this prospect must not be contacted, or null when it is fine. */
    public static function blockReason(BacklinkProspect $p): ?string
    {
        if ($p->status === 'rejected') {
            return 'Rejected prospects cannot be contacted.';
        }
        if (self::suppressed($p->website, $p->source_domain)) {
            return "{$p->source_domain} is on your do-not-contact list.";
        }
        $recent = OutreachDraft::forWebsite($p->website_id)->where('prospect_id', '!=', $p->id)->where('sent_at', '>', now()->subDays(self::DOMAIN_QUIET_DAYS))
            ->whereHas('prospect', fn ($q) => $q->where('source_domain', $p->source_domain))->exists();

        return $recent ? "You already contacted {$p->source_domain} in the last ".self::DOMAIN_QUIET_DAYS.' days.' : null;
    }

    public static function suppress(Website $website, string $domain, ?string $reason): void
    {
        $domain = Url::host($domain);
        $website->suppressions()->firstOrCreate(['domain' => $domain], ['reason' => $reason]);
        $ids = $website->backlinkProspects()->get(['id', 'source_domain', 'status'])
            ->filter(fn ($p) => self::suppressed($website, $p->source_domain) && $p->status !== 'placed')->pluck('id');
        $website->backlinkProspects()->whereIn('id', $ids)->update(['status' => 'rejected']);
        OutreachDraft::whereIn('prospect_id', $ids)->whereNull('sent_at')->update(['status' => 'discarded']);
    }
}
