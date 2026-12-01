<?php

namespace App\Jobs;

use App\Domain\Content\RecommendationWriter;
use App\Models\Recommendation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class WriteRecommendationContent implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public array $backoff = [90];

    public int $timeout = 420;

    public int $uniqueFor = 1200;

    public function __construct(public string $recommendationId)
    {
        $this->onQueue('ai');
    }

    public function uniqueId(): string
    {
        return $this->recommendationId;
    }

    public function handle(RecommendationWriter $writer): void
    {
        $rec = Recommendation::with(['website', 'page', 'keyword'])->find($this->recommendationId);
        if ($rec && RecommendationWriter::supports($rec)) {
            $rec->update(['content_json' => $writer->write($rec) + ['status' => 'ready', 'written_at' => now()->toIso8601String()]]);
        }
    }

    public function failed(Throwable $e): void
    {
        $rec = Recommendation::find($this->recommendationId);
        // Keep an earlier version: a failed rewrite must not lose it.
        $rec?->update(['content_json' => array_merge($rec->content_json ?? [], ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)])]);
    }
}
