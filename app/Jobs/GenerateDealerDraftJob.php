<?php

namespace App\Jobs;

use App\Models\AiContentJob;
use App\Services\AI\AIManager;
use App\Services\AI\AITechnicalLogger;
use App\Services\AI\DealerAiWorkflowService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

final class GenerateDealerDraftJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $jobId) {}

    public function handle(DealerAiWorkflowService $workflow, AIManager $manager): void
    {
        $lock = Cache::lock('dealer-ai-job-'.$this->jobId, 180);
        if (! $lock->get()) {
            return;
        }
        try {
            $job = AiContentJob::findOrFail($this->jobId);
            if (! in_array($job->status->value, ['pending', 'queued'], true)) {
                return;
            }
            $job->update(['status' => 'processing', 'started_at' => now()]);
            try {
                $workflow->generate($job, $manager);
            } catch (\Throwable $error) {
                $job->update(['status' => 'failed', 'error_message' => 'Dealer AI request failed; inspect technical log.',
                    'failed_reason' => 'dealer_ai_failed', 'finished_at' => now()]);
                app(AITechnicalLogger::class)->exception('ai_dealer', $error, $job);
            }
        } finally {
            $lock->release();
        }
    }
}
