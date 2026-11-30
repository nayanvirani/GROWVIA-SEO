<?php

namespace App\Domain\Publishing;

use App\Models\ContentDraft;
use App\Models\Integration;
use App\Models\Submission;
use App\Models\Website;
use App\Support\ActivityLogger;
use App\Support\Enums\ContentStatus;
use Illuminate\Validation\ValidationException;

class PublishingService
{
    public const PLATFORMS = [
        'wordpress' => ['name' => 'WordPress', 'help' => 'A WordPress site you own. In WordPress: Users → Profile → Application Passwords.', 'fields' => ['site_url', 'username', 'secret']],
        'devto' => ['name' => 'DEV (dev.to)', 'help' => 'Your own DEV account. Create a key at dev.to/settings/extensions. Best for technical articles: DEV does not allow posts made mainly for promotion or backlinks.', 'fields' => ['secret']],
    ];

    public function connect(Website $website, string $platform, array $credentials): Integration
    {
        try {
            $label = $this->make($platform, $credentials)->validateConnection();
        } catch (PublishingException $e) {
            throw ValidationException::withMessages(['secret' => $e->getMessage()]);
        }
        $row = Integration::updateOrCreate(
            ['workspace_id' => $website->workspace_id, 'website_id' => $website->id, 'provider' => "publish_{$platform}"],
            ['status' => 'connected', 'encrypted_credentials' => $credentials, 'metadata_json' => ['label' => $label, 'connected_at' => now()->toIso8601String()]]
        );
        ActivityLogger::log($website, 'publishing.connected', $row, ['platform' => $platform]);

        return $row;
    }

    public function disconnect(Website $website, string $platform): void
    {
        $this->connection($website, $platform)?->delete();
        ActivityLogger::log($website, 'publishing.disconnected', null, ['platform' => $platform]);
    }

    public function connection(Website $website, string $platform): ?Integration
    {
        return Integration::where('workspace_id', $website->workspace_id)->where('website_id', $website->id)->where('provider', "publish_{$platform}")->first();
    }

    /** Validate and reserve the one allowed submission for this article and platform. */
    public function queue(ContentDraft $draft, string $platform): Submission
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['platform' => $m]);
        $website = $draft->website;
        $row = $this->connection($website, $platform) ?? $fail('Connect this platform first.');
        if ($website->automationStopped()) {
            $fail('Everything is stopped. Resume automation first.');
        }
        if (! $website->ownership_confirmed) {
            $fail('Confirm that you own this website first.');
        }
        if (! in_array($draft->status, [ContentStatus::ApprovedForExport->value, ContentStatus::Exported->value,
            ContentStatus::PublishedExternally->value, ContentStatus::PerformanceReview->value], true)) {
            $fail('Approve the article first.');
        }
        if ($problem = $this->make($platform, $row->encrypted_credentials)->contentProblem($draft)) {
            $fail($problem);
        }
        $submission = Submission::firstOrCreate(['website_id' => $website->id, 'content_draft_id' => $draft->id, 'platform' => $platform], ['status' => 'queued']);
        if (! $submission->wasRecentlyCreated && Submission::whereKey($submission->id)->where('status', 'failed')->update(['status' => 'queued', 'error' => null]) === 0) {
            $fail('This article was already sent there. It is never posted twice.');
        }

        return $submission->fresh();
    }

    public function send(Submission $submission): void
    {
        // Claim the row: a second worker or retry finds it already taken.
        if (Submission::whereKey($submission->id)->where('status', 'queued')->update(['status' => 'sending']) === 0) {
            return;
        }
        $submission->refresh();
        $draft = $submission->draft;
        try {
            $row = $this->connection($draft->website, $submission->platform);
            if (! $row || $draft->website->automationStopped()) {
                throw new PublishingException($row ? 'Everything is stopped.' : 'The platform was disconnected.');
            }
            $res = $this->make($submission->platform, $row->encrypted_credentials)->createDraft($draft);
            $submission->update(['status' => 'draft', 'external_id' => $res['id'], 'external_url' => $res['url']]);
            ActivityLogger::log($draft->website, 'publishing.draft_created', $submission, ['platform' => $submission->platform]);
        } catch (PublishingException $e) {
            $submission->update(['status' => $e->uncertain ? 'needs_action' : 'failed', 'error' => mb_substr($e->getMessage()
                .($e->uncertain ? ' It may have been created: look in your account before trying again.' : ''), 0, 400)]);
        }
    }

    /** The owner looked in the account and the article is not there: allow sending again. */
    public function confirmNotSent(Submission $submission): void
    {
        Submission::whereKey($submission->id)->where('status', 'needs_action')
            ->update(['status' => 'failed', 'error' => 'You confirmed it was not created. You can send it again.']);
    }

    private function make(string $platform, array $credentials): PublishingPlatform
    {
        return match ($platform) {
            'wordpress' => new WordPressPlatform($credentials),
            'devto' => new DevToPlatform($credentials),
        };
    }
}
