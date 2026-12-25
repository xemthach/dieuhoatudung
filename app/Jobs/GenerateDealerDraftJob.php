<?php

namespace App\Jobs;

use App\Enums\AIContentJobStatus;
use App\Models\AiContentJob;
use App\Services\AI\AIManager;
use App\Services\AI\AITechnicalLogger;
use App\Services\AI\DealerAiWorkflowService;
use App\Services\AI\DealerFactCheckBlockedException;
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
            } catch (DealerFactCheckBlockedException $error) {
                $validationErrors = array_values($error->validationErrors);
                $job->update([
                    'status' => AIContentJobStatus::Blocked,
                    'output_draft' => null,
                    'error_message' => 'Nội dung Dealer bị chặn bởi policy fact-check; cần chỉnh sửa hoặc bổ sung nguồn xác minh.',
                    'failed_reason' => $error->errorCode(),
                    'last_error_code' => $error->errorCode(),
                    'last_error_message' => 'Nội dung bị policy fact-check chặn; cần chỉnh sửa hoặc bổ sung nguồn xác minh.',
                    'validation_errors' => $validationErrors,
                    'finished_at' => now(),
                ]);
                app(AITechnicalLogger::class)->event('ai_dealer', 'policy_blocked', 'Dealer AI draft blocked by fact-check policy.', [
                    'failed_reason' => $error->errorCode(),
                    'claims' => $error->blockedClaims,
                    'fields' => $error->affectedFields,
                    'validation_errors' => $validationErrors,
                ], $job, 'warning');
            } catch (\Throwable $error) {
                $job->update(['status' => AIContentJobStatus::Failed, 'error_message' => 'Dealer AI request failed; inspect technical log.',
                    'failed_reason' => 'dealer_ai_failed', 'finished_at' => now()]);
                app(AITechnicalLogger::class)->exception('ai_dealer', $error, $job);
            }
        } finally {
            $lock->release();
        }
    }
}
