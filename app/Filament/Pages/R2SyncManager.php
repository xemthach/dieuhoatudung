<?php

namespace App\Filament\Pages;

use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class R2SyncManager extends Page implements HasForms, HasTable
{
    use InteractsWithTable;
    protected string $view = 'filament.pages.r2-sync-manager';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('r2.view') ?? false;
    }

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-cloud-arrow-up';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Hệ thống';
    }

    public static function getNavigationLabel(): string
    {
        return 'Media & CDN';
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Quản lý Media & CDN';
    }

    public function getTableQuery()
    {
        return \App\Models\R2SyncJob::query()->latest();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getTableQuery())
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('name')->label('Job Name')->limit(25),
                TextColumn::make('mode')
                    ->badge()
                    ->label('Mode')
                    ->colors([
                        'info' => 'scan_only',
                        'primary' => 'upload_only',
                        'warning' => 'replace_urls_only',
                    ]),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'scanning', 'syncing', 'replacing' => 'warning',
                        'pending' => 'gray',
                        'completed' => 'success',
                        'completed_with_errors' => 'warning',
                        'failed', 'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->description(function ($record) {
                        // Stale detection: pending/in-progress for 5+ minutes
                        if (in_array($record->status, ['pending', 'scanning', 'syncing', 'replacing'])) {
                            if ($record->updated_at && $record->updated_at->diffInMinutes(now()) >= 5) {
                                return 'Stale — có thể bị kẹt (> 5 phút)';
                            }
                        }
                        return null;
                    }),
                \Filament\Tables\Columns\ViewColumn::make('progress')
                    ->label('Tiến độ')
                    ->view('filament.tables.columns.r2-progress'),
                TextColumn::make('duration')
                    ->label('Thời gian')
                    ->getStateUsing(function ($record) {
                        if (!$record->started_at) return '-';
                        $end = $record->finished_at ?? now();
                        return $record->started_at->diffForHumans($end, true);
                    }),
            ])
            ->actions([
                // Run Now - for pending/stale jobs
                \Filament\Actions\Action::make('run_now')
                    ->label('Run Now')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->visible(fn ($record) => in_array($record->status, ['pending']) && auth()->user()?->can('r2.sync'))
                    ->action(function ($record) {
                        abort_unless(auth()->user()?->can('r2.sync'), 403);
                        if ($record->mode === 'upload_only' && ! setting('r2_storage.r2_sync_enabled', false)) {
                            Notification::make()->title('Đồng bộ R2 đang tắt trong Cài đặt website.')->danger()->send();
                            return;
                        }
                        if ($record->mode === 'replace_urls_only' && ! setting('r2_storage.r2_sync_replace_urls_enabled', false)) {
                            Notification::make()->title('Thay URL R2 đang tắt trong Cài đặt website.')->danger()->send();
                            return;
                        }
                        if ($record->mode === 'upload_only' && $this->hasOtherActiveUploadJob($record->id)) {
                            Notification::make()->title('Đã có một job upload R2 khác đang chạy hoặc chờ.')
                                ->warning()->send();
                            return;
                        }
                        try {
                            if ($record->mode === 'scan_only') {
                                $record->update(['status' => 'scanning', 'started_at' => now()]);
                                app(\App\Services\Media\R2SyncService::class)->scanLocalMedia($record);
                                Notification::make()->title('Scan hoàn thành!')->success()->send();
                            } elseif ($record->mode === 'upload_only') {
                                $record->update(['status' => 'syncing', 'started_at' => $record->started_at ?? now()]);
                                \App\Jobs\SyncR2MediaJob::dispatch($record->id);
                                $record->refresh();
                                $this->sendSyncNotification($record);
                            } elseif ($record->mode === 'replace_urls_only') {
                                \App\Jobs\ReplaceMediaUrlsJob::dispatchSync($record->id);
                                Notification::make()->title('Thay thế URL hoàn thành!')->success()->send();
                            }
                        } catch (\Throwable $e) {
                            $code = $record->mode === 'scan_only'
                                ? 'LOCAL_SCAN_FAILED'
                                : app(\App\Services\Media\R2ConnectionService::class)->failureCode($e, 'dispatch');
                            $record->update([
                                'status' => 'failed',
                                'error_message' => $code,
                                'finished_at' => now(),
                            ]);
                            Notification::make()->title('Tác vụ thất bại')->body($code)->danger()->send();
                        }
                    }),
                // Retry - for failed jobs
                \Filament\Actions\Action::make('retry')
                    ->label('Retry')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn ($record) => in_array($record->status, ['failed', 'completed_with_errors'], true) && auth()->user()?->can('r2.sync'))
                    ->action(function ($record) {
                        abort_unless(auth()->user()?->can('r2.sync'), 403);
                        if ($record->mode === 'upload_only' && ! setting('r2_storage.r2_sync_enabled', false)) {
                            Notification::make()->title('Đồng bộ R2 đang tắt trong Cài đặt website.')->danger()->send();
                            return;
                        }
                        if ($record->mode === 'replace_urls_only' && ! setting('r2_storage.r2_sync_replace_urls_enabled', false)) {
                            Notification::make()->title('Thay URL R2 đang tắt trong Cài đặt website.')->danger()->send();
                            return;
                        }
                        if ($record->mode === 'upload_only' && $this->hasOtherActiveUploadJob($record->id)) {
                            Notification::make()->title('Đã có một job upload R2 khác đang chạy hoặc chờ.')
                                ->warning()->send();
                            return;
                        }
                        try {
                            $record->update(['status' => $record->mode === 'upload_only' ? 'syncing' : 'pending', 'error_message' => null, 'finished_at' => null]);

                            if ($record->mode === 'scan_only') {
                                app(\App\Services\Media\R2SyncService::class)->scanLocalMedia($record);
                            } elseif ($record->mode === 'upload_only') {
                                $record->items()->where('status', 'failed')->update([
                                    'status' => 'pending', 'error_message' => null, 'error_code' => null, 'operation' => null,
                                ]);
                                \App\Jobs\SyncR2MediaJob::dispatch($record->id);
                            } else {
                                \App\Jobs\ReplaceMediaUrlsJob::dispatchSync($record->id);
                            }
                            $record->refresh();
                            $this->sendSyncNotification($record, retry: true);
                        } catch (\Throwable $e) {
                            $code = app(\App\Services\Media\R2ConnectionService::class)->failureCode($e, 'dispatch');
                            $record->update([
                                'status' => 'failed',
                                'error_message' => $code,
                                'finished_at' => now(),
                            ]);
                            Notification::make()->title('Thử lại thất bại')->body($code)->danger()->send();
                        }
                    }),
                // Cancel
                \Filament\Actions\Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn ($record) => in_array($record->status, ['pending', 'scanning', 'syncing', 'replacing']) && auth()->user()?->can('r2.sync'))
                    ->action(function ($record) {
                        abort_unless(auth()->user()?->can('r2.sync'), 403);
                        $record->update(['status' => 'cancelled', 'finished_at' => now()]);
                        Notification::make()->title('Đã hủy job')->success()->send();
                    }),
                // Logs
                \Filament\Actions\Action::make('view_items')
                    ->label('Logs')
                    ->icon('heroicon-o-document-text')
                    ->url(fn ($record) => '#'),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test_r2')
                ->label('Kiểm tra kết nối')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->visible(fn (): bool => (bool) auth()->user()?->can('r2.test'))
                ->action(function (\App\Services\Media\R2ConnectionService $svc) {
                    abort_unless(auth()->user()?->can('r2.test'), 403);
                    $res = $svc->testConnection();
                    if ($res['success']) {
                        Notification::make()->title($res['message'])->success()->send();
                    } else {
                        Notification::make()->title($res['message'])->danger()->send();
                    }
                }),

            // ── Scan Local Media ──
            Action::make('scan_local')
                ->label('Quét media local')
                ->icon('heroicon-o-magnifying-glass')
                ->color('gray')
                ->visible(fn (): bool => (bool) auth()->user()?->can('r2.scan'))
                ->action(function (\App\Services\Media\R2SyncService $svc) {
                    abort_unless(auth()->user()?->can('r2.scan'), 403);
                    $job = \App\Models\R2SyncJob::create([
                        'name' => 'Scan Local Storage',
                        'mode' => 'scan_only',
                        'status' => 'scanning',
                        'dry_run' => false,
                        'started_at' => now(),
                    ]);

                    try {
                        $svc->scanLocalMedia($job);
                        $job->refresh();
                        Notification::make()
                            ->title('Scan hoàn thành! Tổng: ' . $job->total_files . ' files')
                            ->success()->send();
                    } catch (\Throwable $e) {
                        $code = 'LOCAL_SCAN_FAILED';
                        $job->update([
                            'status' => 'failed',
                            'error_message' => $code,
                            'finished_at' => now(),
                        ]);
                        Notification::make()->title('Scan thất bại')->body($code)->danger()->send();
                    }
                }),

            // ── Sync Upload to R2 ──
            Action::make('sync_upload')
                ->label('Tải media thiếu lên R2')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                ->visible(fn (): bool => (bool) auth()->user()?->can('r2.sync'))
                ->requiresConfirmation()
                ->modalHeading('Xác nhận Upload lên R2')
                ->modalDescription(fn () => app(\App\Services\Media\R2ConnectionService::class)->configurationStatus()['valid']
                    ? 'Hệ thống sẽ đưa các file đã quét vào hàng đợi upload Cloudflare R2. File chỉ được đánh dấu đồng bộ sau khi xác minh object và lưu metadata.'
                    : 'R2 chưa bật hoặc cấu hình chưa hợp lệ. Hãy kiểm tra trạng thái và cấu hình trong Cài đặt website.')
                ->action(function (\App\Services\Media\R2SyncService $svc) {
                    abort_unless(auth()->user()?->can('r2.sync'), 403);
                    if (! setting('r2_storage.r2_sync_enabled', false)) {
                        Notification::make()->title('Đồng bộ R2 đang tắt trong Cài đặt website.')->danger()->send();
                        return;
                    }
                    if (! app(\App\Services\Media\R2ConnectionService::class)->configurationStatus()['valid']) {
                        Notification::make()
                            ->title('R2 chưa sẵn sàng')
                            ->body('Kiểm tra cấu hình R2 trong Cài đặt website trước khi upload.')
                            ->danger()
                            ->persistent()
                            ->send();
                        return;
                    }

                    $activeJob = \App\Models\R2SyncJob::query()
                        ->where('mode', 'upload_only')
                        ->whereIn('status', ['pending', 'syncing'])
                        ->latest('id')
                        ->first();
                    if ($activeJob) {
                        Notification::make()->title('Đã có tác vụ upload đang chạy hoặc chờ xử lý.')
                            ->body('Job #'.$activeJob->id.' · '.$activeJob->status)->warning()->send();
                        return;
                    }

                    // Check latest completed scan
                    $latestScan = \App\Models\R2SyncJob::where('mode', 'scan_only')
                        ->where('status', 'completed')
                        ->latest()
                        ->first();

                    if (!$latestScan || $latestScan->total_files === 0) {
                        Notification::make()->title('Vui lòng chạy Scan Local Media trước')->danger()->send();
                        return;
                    }

                    $job = \App\Models\R2SyncJob::create([
                        'name' => 'Sync Upload to R2',
                        'mode' => 'upload_only',
                        'status' => 'pending',
                        'dry_run' => false,
                        'started_at' => now(),
                    ]);

                    try {
                        $svc->prepareUploadItems($job);
                        $job->update(['status' => 'syncing', 'started_at' => now()]);
                        \App\Jobs\SyncR2MediaJob::dispatch($job->id);
                        $job->refresh();

                        $this->sendSyncNotification($job);
                    } catch (\Throwable $e) {
                        $code = app(\App\Services\Media\R2ConnectionService::class)->failureCode($e, 'dispatch');
                        $job->update([
                            'status' => 'failed',
                            'error_message' => $code,
                            'finished_at' => now(),
                        ]);
                        Notification::make()->title('Không thể đưa upload vào hàng đợi')
                            ->body($code)->danger()->send();
                    }
                }),

            // ── Dry Run Replace URLs ──
            ActionGroup::make([
            Action::make('dry_run_replace')
                ->label('Chạy thử thay URL')
                ->icon('heroicon-o-document-text')
                ->color('warning')
                ->visible(fn (): bool => (bool) auth()->user()?->can('r2.sync'))
                ->requiresConfirmation()
                ->modalHeading('Dry Run — Kiểm tra thay thế URL')
                ->modalDescription('Chạy thử thay thế URL trong DB (không ghi). Chỉ file đã sync R2 mới được thay.')
                ->action(function (\App\Services\Settings\SettingService $settingService) {
                    abort_unless(auth()->user()?->can('r2.sync'), 403);
                    if (! setting('r2_storage.r2_sync_replace_urls_enabled', false)) {
                        Notification::make()->title('Thay URL R2 đang tắt trong Cài đặt website.')->danger()->send();
                        return;
                    }
                    // Guard: R2 must be enabled
                    if (!setting('r2_storage.r2_enabled', false)) {
                        Notification::make()
                            ->title('R2 đang TẮT')
                            ->body('Cần bật R2 và cấu hình Public URL trước khi thay thế URL.')
                            ->danger()->send();
                        return;
                    }
                    $oldUrls = $settingService->get('r2_storage.r2_old_base_urls', '/storage');
                    $oldUrlsArr = array_values(array_filter(array_map('trim', explode("\n", $oldUrls))));
                    if (empty($oldUrlsArr)) {
                        $oldUrlsArr = ['/storage'];
                    }
                    $newBaseUrl = $settingService->get('r2_storage.r2_new_cdn_base_url') ?: $settingService->get('r2_storage.r2_public_url');
                    
                    if (empty($newBaseUrl)) {
                        Notification::make()->title('Lỗi: Thiếu Public URL. Vui lòng cấu hình trong Site Settings!')->danger()->send();
                        return;
                    }
                    
                    $job = \App\Models\R2SyncJob::create([
                        'name' => 'Dry Run Replace URLs',
                        'mode' => 'replace_urls_only',
                        'status' => 'replacing',
                        'dry_run' => true,
                        'old_base_urls' => $oldUrlsArr,
                        'new_base_url' => $newBaseUrl,
                        'started_at' => now(),
                    ]);

                    try {
                        \App\Jobs\ReplaceMediaUrlsJob::dispatchSync($job->id);
                        $job->refresh();
                        $this->sendUrlReplaceNotification($job, 'Dry Run');
                    } catch (\Throwable $e) {
                        $code = app(\App\Services\Media\R2ConnectionService::class)->failureCode($e, 'replace_urls');
                        $job->update([
                            'status' => 'failed',
                            'error_message' => $code,
                            'finished_at' => now(),
                        ]);
                        Notification::make()->title('Dry Run thất bại')->body($code)->danger()->send();
                    }
                }),

            // ── Real Replace URLs ──
            Action::make('run_replace')
                ->label('Áp dụng thay URL thật')
                ->icon('heroicon-o-check-circle')
                ->color('danger')
                ->visible(fn (): bool => (bool) auth()->user()?->can('r2.sync'))
                ->requiresConfirmation()
                ->modalHeading('⚠️ Thay thế URL thật — Không thể undo')
                ->modalDescription('Hệ thống sẽ thay thế URL trong DB. Chỉ file đã xác nhận sync R2 mới được thay. Đảm bảo đã chạy Dry Run trước.')
                ->action(function (\App\Services\Settings\SettingService $settingService) {
                    abort_unless(auth()->user()?->can('r2.sync'), 403);
                    if (! setting('r2_storage.r2_sync_replace_urls_enabled', false)) {
                        Notification::make()->title('Thay URL R2 đang tắt trong Cài đặt website.')->danger()->send();
                        return;
                    }
                    // Guard: R2 must be enabled
                    if (!setting('r2_storage.r2_enabled', false)) {
                        Notification::make()
                            ->title('R2 đang TẮT')
                            ->body('Cần bật R2 và cấu hình Public URL trước khi thay thế URL.')
                            ->danger()->send();
                        return;
                    }
                    $oldUrls = $settingService->get('r2_storage.r2_old_base_urls', '/storage');
                    $oldUrlsArr = array_values(array_filter(array_map('trim', explode("\n", $oldUrls))));
                    if (empty($oldUrlsArr)) {
                        $oldUrlsArr = ['/storage'];
                    }
                    $newBaseUrl = $settingService->get('r2_storage.r2_new_cdn_base_url') ?: $settingService->get('r2_storage.r2_public_url');
                    
                    if (empty($newBaseUrl)) {
                        Notification::make()->title('Lỗi: Thiếu Public URL. Vui lòng cấu hình trong Site Settings!')->danger()->send();
                        return;
                    }

                    $lastDryRun = \App\Models\R2SyncJob::where('mode', 'replace_urls_only')
                        ->where('dry_run', true)->latest('id')->first();
                    if (! $lastDryRun || ! in_array($lastDryRun->status, ['completed', 'completed_with_errors'], true)
                        || $lastDryRun->old_base_urls !== $oldUrlsArr
                        || $lastDryRun->new_base_url !== $newBaseUrl
                        || $lastDryRun->updated_at?->lt(now()->subHour())) {
                        Notification::make()->title('Vui lòng chạy Dry Run trước với cấu hình URL hiện tại.')
                            ->danger()->send();
                        return;
                    }
                    
                    $job = \App\Models\R2SyncJob::create([
                        'name' => 'Real Replace URLs',
                        'mode' => 'replace_urls_only',
                        'status' => 'replacing',
                        'dry_run' => false,
                        'old_base_urls' => $oldUrlsArr,
                        'new_base_url' => $newBaseUrl,
                        'started_at' => now(),
                    ]);

                    try {
                        \App\Jobs\ReplaceMediaUrlsJob::dispatchSync($job->id);
                        $job->refresh();
                        $this->sendUrlReplaceNotification($job, 'Thay thế URL');
                    } catch (\Throwable $e) {
                        $code = app(\App\Services\Media\R2ConnectionService::class)->failureCode($e, 'replace_urls');
                        $job->update([
                            'status' => 'failed',
                            'error_message' => $code,
                            'finished_at' => now(),
                        ]);
                        Notification::make()->title('Thay thế URL thất bại')->body($code)->danger()->send();
                    }
                }),
            ])
                ->label('Di chuyển URL')
                ->icon('heroicon-o-arrows-right-left')
                ->color('warning'),
        ];
    }

    private function sendSyncNotification(\App\Models\R2SyncJob $job, bool $retry = false): void
    {
        $processed = (int) $job->synced_files + (int) $job->failed_files + (int) $job->skipped_files;
        $title = $job->status === 'syncing'
            ? ($retry ? 'Đã đưa tác vụ thử lại vào hàng đợi.' : 'Đã đưa đồng bộ media vào hàng đợi.')
            : "Đã xử lý {$processed}/{$job->total_files}: {$job->synced_files} thành công, {$job->failed_files} thất bại, {$job->skipped_files} bỏ qua.";
        $notification = Notification::make()->title($title);
        match ($job->status) {
            'completed' => $notification->success(),
            'completed_with_errors' => $notification->warning(),
            'syncing' => $notification->info(),
            default => $notification->danger(),
        };
        $notification->send();
    }

    private function sendUrlReplaceNotification(\App\Models\R2SyncJob $job, string $label): void
    {
        $notification = Notification::make()
            ->title($label.': '.$job->replaced_occurrences.' URL đã thay, '.$job->skipped_files.' bỏ qua.');
        if (filled($job->error_message)) $notification->body($job->error_message);

        match ($job->status) {
            'completed' => $notification->success(),
            'completed_with_errors' => $notification->warning(),
            default => $notification->danger(),
        };
        $notification->send();
    }

    private function hasOtherActiveUploadJob(int $jobId): bool
    {
        return \App\Models\R2SyncJob::query()
            ->where('mode', 'upload_only')
            ->whereIn('status', ['pending', 'syncing'])
            ->whereKeyNot($jobId)
            ->exists();
    }
}
