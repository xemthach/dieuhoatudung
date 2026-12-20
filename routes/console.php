<?php

use App\Services\Catalogue\HvacCatalogue;
use App\Services\Catalogue\HvacExchange;
use App\Services\Catalogue\HvacExchangeApply;
use App\Services\Catalogue\HvacLegacyMapping;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('hvac:legacy-map {--apply : Ghi ứng viên vào lớp taxonomy HVAC}', function (HvacLegacyMapping $mapping, HvacCatalogue $catalogue): void {
    $counts = $mapping->run($catalogue, (bool) $this->option('apply'));
    $this->line(json_encode(['mode' => $this->option('apply') ? 'CANDIDATE' : 'DRY_RUN', 'categories' => $counts], JSON_THROW_ON_ERROR));
})->purpose('Kiểm kê và đề xuất mapping taxonomy từ danh mục legacy');

Artisan::command('hvac:exchange-export {path}', function (HvacExchange $exchange): void {
    $exchange->write($this->argument('path'), $exchange->package());
    $this->info('Đã xuất gói HVAC.');
})->purpose('Xuất gói taxonomy và evidence HVAC ra XLSX, CSV hoặc JSON');

Artisan::command('hvac:exchange-stage {path}', function (HvacExchange $exchange): void {
    $id = $exchange->stage($exchange->read($this->argument('path')));
    $this->info('Gói HVAC ứng viên #'.$id);
})->purpose('Kiểm tra gói HVAC và lưu ứng viên chờ duyệt');

Artisan::command('hvac:exchange-apply {package} {--reviewer=} {--reviewed-map=}', function (HvacExchangeApply $apply): void {
    $reviewer = \App\Models\User::findOrFail((int) $this->option('reviewer'));
    $map = $this->option('reviewed-map');
    $apply->apply((int) $this->argument('package'), $reviewer,
        $map ? json_decode(file_get_contents($map), true, flags: JSON_THROW_ON_ERROR) : []);
    $this->info('Đã áp dụng các dòng có đủ bằng chứng local.');
})->purpose('Áp dụng gói HVAC với trích dẫn đã được duyệt độc lập');

Schedule::command('ai:jobs-recover-stuck')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('ai:queue-health --record')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('ai:technical-logs-cleanup --days=30 --force')
    ->dailyAt('03:20')
    ->withoutOverlapping();

Schedule::command('google-ads:upload-offline-conversions --limit=50')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('products:audit-category-technical-schema --report')
    ->dailyAt('02:40')
    ->withoutOverlapping();

Schedule::command('products:audit-technical-specs --report')
    ->dailyAt('03:10')
    ->withoutOverlapping();
