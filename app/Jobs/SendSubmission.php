<?php

namespace App\Jobs;

use App\Domain\Publishing\PublishingService;
use App\Models\Submission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SendSubmission implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Never repeated automatically: a repeat could create a duplicate post. */
    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public string $submissionId)
    {
        $this->onQueue('high');
    }

    public function handle(PublishingService $publishing): void
    {
        if ($s = Submission::find($this->submissionId)) {
            $publishing->send($s);
        }
    }

    public function failed(Throwable $e): void
    {
        Submission::whereKey($this->submissionId)->where('status', 'sending')
            ->update(['status' => 'needs_action', 'error' => 'Interrupted while sending. Look in your account before trying again.']);
    }
}
