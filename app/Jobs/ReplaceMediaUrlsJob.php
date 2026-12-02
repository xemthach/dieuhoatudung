<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ReplaceMediaUrlsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 3600;

    public function __construct(public int $jobId)
    {
    }

    public function handle(\App\Services\Media\MediaUrlReplaceService $replaceService): void
    {
        $job = \App\Models\R2SyncJob::find($this->jobId);
        if (!$job || $job->status === 'cancelled') return;

        $settings = app(\App\Services\Settings\SettingService::class);
        $settings->forgetCache('r2_sync_replace_urls_enabled', 'r2_storage');
        if (! $settings->get('r2_storage.r2_sync_replace_urls_enabled', false)) {
            $job->update(['status' => 'failed', 'error_message' => 'R2_URL_REPLACE_DISABLED', 'finished_at' => now()]);
            return;
        }

        $job->update(['started_at' => now()]);
        
        try {
            $replaceService->replaceUrls($job);
        } catch (\Throwable $error) {
            $job->update([
                'status' => 'failed',
                'error_message' => app(\App\Services\Media\R2ConnectionService::class)->failureCode($error, 'replace_urls'),
                'finished_at' => now(),
            ]);
        }
    }
}
