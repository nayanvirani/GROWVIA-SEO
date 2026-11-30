<?php

namespace App\Domain\Backlink;

use App\Models\Backlink;
use App\Models\Website;
use App\Notifications\LinkChanged;
use App\Support\Notifier;
use App\Support\Security\SafeFetcher;
use App\Support\Url;
use Illuminate\Support\Str;

/**
 * Verifies that known backlinks still exist and keeps an immutable history. One failed check never
 * marks a link lost: it must be missing again at least CONFIRM_HOURS later. A page that cannot be
 * opened (blocked, down) says nothing about the link.
 */
class LinkMonitor
{
    public const CONFIRM_HOURS = 20;

    private const MAX_PER_RUN = 60;

    public function run(Website $website): array
    {
        $counts = [];
        $links = $website->backlinks()->whereNull('competitor_id')
            ->where(fn ($q) => $q->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<', now()->subDays(7))
                ->orWhere(fn ($w) => $w->whereNotNull('missing_since')->where('status', '!=', 'lost')
                    ->where('last_checked_at', '<', now()->subHours(self::CONFIRM_HOURS))))
            ->orderBy('last_checked_at')->limit(self::MAX_PER_RUN)->get();
        foreach ($links as $link) {
            $result = $this->check($link);
            $counts[$result] = ($counts[$result] ?? 0) + 1;
        }

        return ['checked' => $links->count(), 'results' => $counts, 'new_links' => $this->findNewLinks($website)];
    }

    /** @return string found | missing | inaccessible | blocked | unknown */
    public function check(Backlink $link): string
    {
        $website = $link->website;
        $seen = $this->look($link->source_url, $website);
        $link->checks()->create([
            'website_id' => $website->id, 'result' => $seen['result'], 'http_status' => $seen['status'], 'final_url' => $seen['final_url'],
            'anchor_text' => $seen['anchor'], 'rel_attributes' => $seen['rel'], 'note' => $seen['note'],
        ]);

        if ($seen['result'] === 'found') {
            $oldRel = $link->rel_attributes;
            $hadCheck = $link->last_checked_at !== null;
            $wasLost = $link->status === 'lost';
            $link->update(['status' => 'active', 'missing_since' => null, 'last_seen_at' => now(), 'last_checked_at' => now(),
                'anchor_text' => $seen['anchor'], 'rel_attributes' => $seen['rel']]);
            if ($wasLost) {
                Notifier::website($website, new LinkChanged($link, 'A lost link is back', "{$link->source_domain} links to you again."));
            } elseif ($hadCheck && (string) $oldRel !== (string) $seen['rel']) {
                Notifier::website($website, new LinkChanged($link, 'A link changed', "{$link->source_domain}: \"".($oldRel ?: 'followed').'" is now "'.($seen['rel'] ?: 'followed').'".'));
            }
        } elseif ($seen['result'] === 'missing') {
            $confirmed = $link->missing_since && $link->missing_since->lte(now()->subHours(self::CONFIRM_HOURS));
            $newlyLost = $confirmed && $link->status !== 'lost';
            $link->update(['missing_since' => $link->missing_since ?? now(), 'last_checked_at' => now(),
                'status' => $confirmed || $link->status === 'lost' ? 'lost' : 'checking']);
            if ($newlyLost) {
                $this->markListingGone($link);
                Notifier::website($website, new LinkChanged($link, 'A backlink was lost', "{$link->source_domain} no longer links to you (checked twice)."));
            }
        } else {
            $link->update(['last_checked_at' => now()]);
        }

        return $seen['result'];
    }

    /** Sites you contacted: did they add your link? */
    private function findNewLinks(Website $website): int
    {
        $found = 0;
        $prospects = $website->backlinkProspects()->whereIn('status', ['contacted', 'replied'])->get()
            ->filter(fn ($p) => ($p->evidence_json['link_checked_at'] ?? '') < now()->subDays(7)->toDateString())->take(20);
        foreach ($prospects as $p) {
            $seen = $this->look($p->source_url, $website);
            $p->update(['evidence_json' => array_merge($p->evidence_json ?? [], ['link_checked_at' => now()->toDateString()])]);
            if ($seen['result'] !== 'found') {
                continue;
            }
            $link = Backlink::recordSeen($website, $p->source_url, $seen['href'],
                ['anchor_text' => $seen['anchor'], 'rel_attributes' => $seen['rel'], 'provider' => 'outreach', 'last_checked_at' => now()]);
            $p->update(['status' => 'placed']);
            Notifier::website($website, new LinkChanged($link, 'New backlink', "{$p->source_domain} added a link to you after your message."));
            $found++;
        }

        return $found;
    }

    private function look(string $url, Website $website): array
    {
        $res = SafeFetcher::get($url);
        $out = ['result' => 'unknown', 'status' => $res['status'], 'final_url' => $res['final_url'], 'href' => null, 'anchor' => null, 'rel' => null, 'note' => $res['error']];

        if (in_array($res['status'], [404, 410], true)) {
            return ['result' => 'missing', 'note' => 'The page no longer exists'] + $out;
        }
        if (in_array($res['status'], [401, 403, 429], true) || str_contains((string) $res['error'], 'robots.txt')) {
            return ['result' => 'blocked'] + $out;
        }
        if ($res['status'] === null || $res['status'] >= 400) {
            return ['result' => 'inaccessible'] + $out;
        }
        if (! $res['html']) {
            return $out;
        }

        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$res['html'], LIBXML_NONET | LIBXML_NOERROR);
        foreach ($doc->getElementsByTagName('a') as $a) {
            $href = trim($a->getAttribute('href'));
            $href = str_starts_with($href, '//') ? 'https:'.$href : $href;
            if (preg_match('#^https?://#i', $href) && rescue(fn () => Url::host($href), null, false) === $website->normalized_host) {
                return ['result' => 'found', 'href' => Url::normalize($href), 'anchor' => Str::limit(trim($a->textContent), 200),
                    'rel' => Str::limit(trim($a->getAttribute('rel')), 200, '') ?: null, 'note' => null] + $out;
            }
        }

        if (mb_strlen($res['html']) >= SafeFetcher::MAX_BYTES) {
            return ['note' => 'The page is too large to check completely'] + $out;
        }

        return ['result' => 'missing', 'note' => 'The page loads but does not link to your website'] + $out;
    }

    private function markListingGone(Backlink $link): void
    {
        foreach ($link->website->listings()->where('status', 'live')->whereNotNull('listing_url')->get() as $row) {
            if (rescue(fn () => Url::host($row->listing_url), null, false) === $link->source_domain) {
                $row->update(['status' => 'submitted', 'checked_at' => now(), 'check_result' => 'The link to your website disappeared (checked twice). Open the listing and fix it.']);
            }
        }
    }
}
