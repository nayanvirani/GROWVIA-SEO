<?php

namespace App\Http\Controllers\Web;

use App\Domain\Backlink\LinkMonitor;
use App\Domain\Backlink\OutreachPolicy;
use App\Domain\Content\ContentService;
use App\Domain\Publishing\PublishingService;
use App\Http\Controllers\Controller;
use App\Jobs\RunAutomation;
use App\Jobs\SendSubmission;
use App\Models\Backlink;
use App\Models\ContentDraft;
use App\Models\DomainSuppression;
use App\Models\OutreachDraft;
use App\Models\Submission;
use App\Models\Website;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Link tracker, do-not-contact list and the owner's connected publishing accounts. */
class LinkController extends Controller
{
    public function index(Website $website): Response
    {
        $links = $website->backlinks()->whereNull('competitor_id');
        $sent = OutreachDraft::forWebsite($website)->where('is_follow_up', false)->whereNotNull('sent_at')->count();
        $placed = $website->backlinkProspects()->where('status', 'placed')->whereHas('outreachDrafts', fn ($q) => $q->whereNotNull('sent_at'))->count();

        return Inertia::render('links/Index', [
            'links' => (clone $links)->with(['checks' => fn ($q) => $q->limit(10)])->orderByRaw("CASE status WHEN 'lost' THEN 1 WHEN 'checking' THEN 2 ELSE 3 END")->latest('first_seen_at')->limit(200)->get(),
            'stats' => ['live' => (clone $links)->where('status', 'active')->count(), 'checking' => (clone $links)->where('status', 'checking')->count(),
                'lost' => (clone $links)->where('status', 'lost')->count(), 'sent' => $sent, 'placed' => $placed],
            'lastRun' => $website->automationRuns()->where('automation_key', 'link_monitor')->latest('started_at')->first(),
            'suppressions' => $website->suppressions()->orderBy('domain')->get(['id', 'domain', 'reason']),
        ]);
    }

    public function recheck(Website $website, Backlink $backlink, LinkMonitor $monitor): RedirectResponse
    {
        $this->authorize('update', $backlink);
        $result = $monitor->check($backlink);

        return back()->with($result === 'found' ? 'success' : 'error', match ($result) {
            'found' => 'The link is there.',
            'missing' => 'No link found on this check. It counts as lost only if a second check, about a day later, agrees.',
            'blocked' => 'That site does not allow automatic checks. Open it yourself to be sure.',
            default => 'The page could not be opened, so the link status is unchanged.',
        });
    }

    public function monitor(Website $website): RedirectResponse
    {
        $this->authorize('update', $website);
        RunAutomation::dispatch($website->id, 'link_monitor', 'manual');

        return back()->with('success', 'Checking your links. Results appear here shortly.');
    }

    public function export(Website $website, ContentService $content)
    {
        $rows = [['source_url', 'target_url', 'anchor', 'rel', 'status', 'first_seen', 'last_seen', 'last_checked']];
        foreach ($website->backlinks()->whereNull('competitor_id')->orderBy('source_domain')->get() as $l) {
            $rows[] = [$l->source_url, $l->target_url, $l->anchor_text, $l->rel_attributes, $l->status, $l->first_seen_at?->toDateString(), $l->last_seen_at?->toDateString(), $l->last_checked_at?->toDateString()];
        }

        return response($content->csv($rows), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="backlinks-'.$website->normalized_host.'.csv"']);
    }

    public function suppress(Request $request, Website $website): RedirectResponse
    {
        $this->authorize('update', $website);
        $data = $request->validate(['domain' => ['required', 'string', 'max:255', 'regex:/^(https?:\/\/)?[a-z0-9.-]+\.[a-z]{2,}(\/.*)?$/i'], 'reason' => ['nullable', 'string', 'max:200']]);
        OutreachPolicy::suppress($website, $data['domain'], $data['reason'] ?? null);
        ActivityLogger::log($website, 'outreach.suppressed', null, $data);

        return back()->with('success', 'Added. Nothing will be drafted for this site again.');
    }

    public function unsuppress(Website $website, DomainSuppression $suppression): RedirectResponse
    {
        $this->authorize('update', $suppression);
        $suppression->delete();

        return back();
    }

    public function publishing(Website $website, PublishingService $publishing): Response
    {
        return Inertia::render('publishing/Index', [
            'platforms' => collect(PublishingService::PLATFORMS)->map(function ($p, $key) use ($website, $publishing) {
                $row = $publishing->connection($website, $key);

                return $p + ['key' => $key, 'can_publish' => $key === 'devto', 'label' => $row?->metadata_json['label'] ?? null];
            })->values(),
            'submissions' => $website->submissions()->with('draft:id,title')->latest()->limit(50)->get(),
            'drafts' => $website->contentDrafts()->whereIn('status', ['approved_for_export', 'exported', 'published_externally', 'performance_review'])->latest()->get(['id', 'title', 'published_url']),
        ]);
    }

    public function connect(Request $request, Website $website, string $platform, PublishingService $publishing): RedirectResponse
    {
        abort_unless(isset(PublishingService::PLATFORMS[$platform]), 404);
        $this->authorize('manage', $website->workspace);
        $wp = $platform === 'wordpress';
        $publishing->connect($website, $platform, $request->validate([
            'site_url' => [$wp ? 'required' : 'exclude', 'url:https', 'max:300'],
            'username' => [$wp ? 'required' : 'exclude', 'string', 'max:100'],
            'secret' => ['required', 'string', 'max:300'],
        ]));

        return back()->with('success', 'Connected.');
    }

    public function disconnect(Website $website, string $platform, PublishingService $publishing): RedirectResponse
    {
        abort_unless(isset(PublishingService::PLATFORMS[$platform]), 404);
        $this->authorize('manage', $website->workspace);
        $publishing->disconnect($website, $platform);

        return back()->with('success', 'Disconnected and its key deleted.');
    }

    public function submit(Request $request, Website $website, ContentDraft $draft, PublishingService $publishing): RedirectResponse
    {
        $this->authorize('update', $draft);
        $data = $request->validate(['platform' => ['required', Rule::in(array_keys(PublishingService::PLATFORMS))], 'publish' => ['sometimes', 'boolean']]);
        $publish = (bool) ($data['publish'] ?? false);
        SendSubmission::dispatch($publishing->queue($draft, $data['platform'], $publish)->id);

        return back()->with('success', $publish ? 'Publishing now. The link appears in History in a few seconds.' : 'Sending as a draft. Review and publish it on the platform.');
    }

    public function confirmNotSent(Website $website, Submission $submission, PublishingService $publishing): RedirectResponse
    {
        $this->authorize('update', $submission);
        $publishing->confirmNotSent($submission);

        return back();
    }

    public function stop(Request $request, Website $website): RedirectResponse
    {
        $this->authorize('update', $website);
        $stopped = (bool) $request->validate(['stopped' => ['required', 'boolean']])['stopped'];
        $website->update(['settings_json' => array_merge($website->settings_json ?? [], ['automation_stopped' => $stopped])]);
        ActivityLogger::log($website, $stopped ? 'automation.stopped' : 'automation.resumed');

        return back()->with('success', $stopped ? 'Everything is stopped.' : 'Automation resumed.');
    }
}
