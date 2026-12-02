<?php

namespace App\Jobs;

use App\Models\MediaFile;
use App\Models\R2SyncItem;
use App\Models\R2SyncJob;
use App\Services\Media\R2ConnectionService;
use App\Services\Media\R2ObjectWriter;
use App\Services\Media\R2SyncService;
use App\Services\Settings\SettingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class SyncR2MediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;
    public int $tries = 3;
    public array $backoff = [30, 120];

    public function __construct(public int $jobId) {}

    public function handle(R2ConnectionService $connection, R2SyncService $sync, SettingService $settings): void
    {
        $lock = Cache::lock('r2-media-sync', 3660);
        if (! $lock->get()) {
            $job = R2SyncJob::find($this->jobId);
            if ($job && $job->status !== 'cancelled') {
                $job->update([
                    'status' => 'failed',
                    'error_message' => 'R2_SYNC_ALREADY_RUNNING',
                    'finished_at' => now(),
                ]);
            }
            return;
        }
        try {
            $job = R2SyncJob::find($this->jobId);
            if (! $job || $job->status === 'cancelled') return;
            try {
                $settings->forgetCache('r2_sync_enabled', 'r2_storage');
                if (! $settings->get('r2_storage.r2_sync_enabled', false)) {
                    throw new \RuntimeException('R2_SYNC_DISABLED');
                }
                $disk = $connection->getDisk();
                if (! $disk) throw new \RuntimeException('R2_CONFIG_MISSING');
            } catch (\Throwable $error) {
                $code = $connection->failureCode($error, 'configuration');
                R2SyncItem::where('r2_sync_job_id', $job->id)->where('status', 'pending')->update([
                    'status' => 'failed', 'error_code' => $code, 'operation' => 'configuration', 'error_message' => $code,
                ]);
                $counts = $this->itemCounts($job);
                $job->update([
                    'status' => 'failed', 'error_message' => $code,
                    'synced_files' => $counts['uploaded'],
                    'failed_files' => $counts['failed'],
                    'skipped_files' => $counts['skipped'],
                    'finished_at' => now(),
                ]);
                return;
            }
            $job->update(['status' => 'syncing', 'started_at' => $job->started_at ?? now()]);
            $this->refreshJobCounts($job);
            foreach (R2SyncItem::where('r2_sync_job_id', $job->id)->where('status', 'pending')->cursor() as $item) {
                if ($job->fresh()->status === 'cancelled') break;
                $operation = 'local_read';
                $item->update([
                    'attempt_count' => (int) $item->attempt_count + 1,
                    'last_attempted_at' => now(),
                    'operation' => $operation,
                    'error_code' => null,
                    'error_message' => null,
                ]);
                try {
                    $local = Storage::disk('public');
                    if (! $local->exists($item->local_path)) throw new \RuntimeException('LOCAL_FILE_MISSING');
                    if ($local->size($item->local_path) > 5 * 1024 * 1024 * 1024) {
                        throw new \RuntimeException('R2_SINGLE_PUT_LIMIT');
                    }
                    $localStream = $local->readStream($item->local_path);
                    if (! is_resource($localStream)) throw new \RuntimeException('LOCAL_READ_FAILED');
                    $localHash = $this->streamHash($localStream);
                    $operation = 'r2_head';
                    if ($disk->fileExists($item->r2_key)) {
                        $operation = 'r2_compare';
                        $item->update(['operation' => $operation]);
                        if (! hash_equals($localHash, $this->streamHash($disk->readStream($item->r2_key)))) {
                            throw new \RuntimeException('R2_OBJECT_CONFLICT');
                        }
                    } else {
                        $operation = 'r2_upload';
                        $item->update(['operation' => $operation]);
                        $stream = $local->readStream($item->local_path);
                        if (! is_resource($stream)) throw new \RuntimeException('LOCAL_READ_FAILED');
                        try {
                            $created = app(R2ObjectWriter::class)->createIfAbsent($disk, $item->r2_key, $stream, $item->mime_type);
                            if (! $created) {
                                $operation = 'r2_compare';
                                $item->update(['operation' => $operation]);
                            }
                        } finally {
                            if (is_resource($stream)) fclose($stream);
                        }
                        $operation = $created ? 'r2_verify' : 'r2_compare';
                        $item->update(['operation' => $operation]);
                        if (! $disk->fileExists($item->r2_key)) {
                            throw new \RuntimeException('R2_VERIFY_FAILED');
                        }
                        if (! hash_equals($localHash, $this->streamHash($disk->readStream($item->r2_key)))) {
                            throw new \RuntimeException('R2_OBJECT_CONFLICT');
                        }
                    }
                    $publicUrl = $sync->buildPublicUrl($item->r2_key);
                    $deleteLocal = (bool) $settings->get('r2_storage.r2_sync_delete_local_after_upload', false);
                    if ($deleteLocal) {
                        $operation = 'cdn_verify';
                        $item->update(['operation' => $operation]);
                        if (! $publicUrl || ! $this->cdnMatches($publicUrl, $localHash)) {
                            throw new \RuntimeException('R2_CDN_VERIFY_FAILED');
                        }
                    }
                    $operation = 'metadata_commit';
                    DB::transaction(function () use ($item, $publicUrl): void {
                        MediaFile::updateOrCreate(['path' => $item->local_path], [
                            'disk' => 'r2', 'is_synced_to_r2' => true,
                            'r2_key' => $item->r2_key, 'public_url' => $publicUrl,
                        ]);
                        $item->update([
                            'status' => 'uploaded', 'error_code' => null,
                            'operation' => 'remote_verify', 'error_message' => null,
                        ]);
                    });
                    Cache::forget('media_r2_object_key_v3_'.md5((string) $item->local_path));
                    if ($deleteLocal) {
                        $operation = 'local_delete';
                        if (! $local->delete($item->local_path)) throw new \RuntimeException('LOCAL_DELETE_FAILED');
                        $item->update(['operation' => $operation]);
                    }
                } catch (\Throwable $error) {
                    $code = in_array($error->getMessage(), [
                        'LOCAL_FILE_MISSING', 'LOCAL_READ_FAILED', 'LOCAL_DELETE_FAILED',
                        'R2_OBJECT_CONFLICT', 'R2_UPLOAD_FAILED', 'R2_VERIFY_FAILED', 'R2_READ_FAILED',
                        'R2_SINGLE_PUT_LIMIT', 'R2_CDN_VERIFY_FAILED',
                    ], true) ? $error->getMessage() : $connection->failureCode($error, $operation);
                    $item->update([
                        'status' => 'failed', 'error_code' => $code,
                        'operation' => $operation, 'error_message' => $code,
                    ]);
                }
                $this->refreshJobCounts($job);
            }
            $counts = $this->itemCounts($job);
            $synced = $counts['uploaded'];
            $failed = $counts['failed'];
            $pending = $counts['pending'];
            $status = $job->fresh()->status === 'cancelled' ? 'cancelled' : match (true) {
                $pending > 0 => 'failed',
                $failed > 0 && $synced > 0 => 'completed_with_errors',
                $failed > 0 || $synced === 0 => 'failed',
                default => 'completed',
            };
            $job->update(['status' => $status, 'synced_files' => $synced, 'failed_files' => $failed,
                'skipped_files' => $counts['skipped'], 'finished_at' => now()]);
        } catch (\Throwable $error) {
            $code = $connection->failureCode($error, 'sync_job');
            try {
                $job = R2SyncJob::find($this->jobId);
                if ($job && $job->status !== 'cancelled') {
                    R2SyncItem::where('r2_sync_job_id', $job->id)->where('status', 'pending')->update([
                        'status' => 'failed', 'error_code' => $code, 'operation' => 'worker', 'error_message' => $code,
                    ]);
                    $counts = $this->itemCounts($job);
                    $job->update([
                        'status' => $counts['uploaded'] > 0 ? 'completed_with_errors' : 'failed',
                        'error_message' => $code,
                        'synced_files' => $counts['uploaded'],
                        'failed_files' => $counts['failed'],
                        'skipped_files' => $counts['skipped'],
                        'finished_at' => now(),
                    ]);
                }
            } catch (\Throwable) {
                R2SyncJob::whereKey($this->jobId)->whereNotIn('status', ['cancelled'])->update([
                    'status' => 'failed', 'error_message' => $code, 'finished_at' => now(),
                ]);
            }
        } finally {
            $lock->release();
        }
    }

    /** @return array{pending:int,uploaded:int,failed:int,skipped:int} */
    private function itemCounts(R2SyncJob $job): array
    {
        $counts = R2SyncItem::where('r2_sync_job_id', $job->id)
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        return [
            'pending' => (int) ($counts['pending'] ?? 0),
            'uploaded' => (int) ($counts['uploaded'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'skipped' => (int) ($counts['skipped'] ?? 0),
        ];
    }

    private function refreshJobCounts(R2SyncJob $job): void
    {
        $counts = $this->itemCounts($job);
        $job->update([
            'synced_files' => $counts['uploaded'],
            'failed_files' => $counts['failed'],
            'skipped_files' => $counts['skipped'],
        ]);
    }

    public function failed(?\Throwable $error): void
    {
        $job = R2SyncJob::find($this->jobId);
        if (! $job || $job->status === 'cancelled') return;
        $code = app(R2ConnectionService::class)->failureCode($error ?? new \RuntimeException('R2_CONNECTION_FAILED'));
        R2SyncItem::where('r2_sync_job_id', $job->id)->where('status', 'pending')->update([
            'status' => 'failed', 'error_code' => $code, 'operation' => 'worker', 'error_message' => $code,
        ]);
        $counts = $this->itemCounts($job);
        $job->update([
            'status' => $counts['uploaded'] > 0 ? 'completed_with_errors' : 'failed',
            'synced_files' => $counts['uploaded'],
            'failed_files' => $counts['failed'],
            'skipped_files' => $counts['skipped'],
            'error_message' => $code,
            'finished_at' => now(),
        ]);
    }

    private function streamHash(mixed $stream): string
    {
        if (! is_resource($stream)) throw new \RuntimeException('R2_READ_FAILED');
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private function cdnMatches(string $url, string $expectedHash): bool
    {
        try {
            $response = Http::withOptions(['stream' => true])->timeout(60)->get($url);
            if (! $response->successful()) return false;

            $body = $response->toPsrResponse()->getBody();
            try {
                $hash = hash_init('sha256');
                while (! $body->eof()) {
                    hash_update($hash, $body->read(1024 * 1024));
                }
                return hash_equals($expectedHash, hash_final($hash));
            } finally {
                $body->close();
            }
        } catch (\Throwable) {
            return false;
        }
    }
}
