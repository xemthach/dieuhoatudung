<?php

declare(strict_types=1);

use App\Models\Faq;
use App\Models\User;
use App\Services\Settings\SettingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.sqlite.database');
if (config('database.default') !== 'sqlite' || basename($database) !== 'faq-browser-isolated.sqlite') {
    fwrite(STDERR, "Refusing to seed a non-isolated FAQ browser database: ".json_encode([
        'default' => config('database.default'),
        'database' => $database,
    ], JSON_UNESCAPED_SLASHES)."\n");
    exit(2);
}

foreach (['RolePermissionSeeder', 'AdminUserSeeder', 'SiteSettingSeeder'] as $seeder) {
    if (Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]) !== 0) {
        throw new RuntimeException('FAQ isolated seeder failed: '.$seeder);
    }
    echo $seeder." completed.\n";
}

$reviewer = User::query()->first() ?? User::factory()->create([
    'email' => 'faq-browser@example.test',
    'password' => Hash::make('password'),
]);

app(SettingService::class)->set('faq.global', [
    'enabled' => true,
    'page_size' => 12,
    'initial_limit' => 6,
    'first_open' => false,
    'search_enabled' => true,
    'highlight_enabled' => true,
    'feedback_enabled' => true,
    'debounce_ms' => 300,
    'schema_enabled' => true,
    'zero_result_logging' => true,
], type: 'json');

$publish = static function (Faq $faq, User $reviewer): void {
    DB::table('faqs')->where('id', $faq->id)->update([
        'status' => 'published',
        'is_active' => true,
        'reviewed_by' => $reviewer->id,
        'reviewed_at' => now(),
        'published_at' => now(),
    ]);
};

$inverter = Faq::factory()->create([
    'question' => 'Máy lạnh inverter tiết kiệm điện như thế nào?',
    'answer' => 'Inverter điều chỉnh vòng tua máy nén để giữ nhiệt ổn định và giảm điện năng.',
    'sort_order' => 1,
    'is_global' => true,
]);
$publish($inverter, $reviewer);

$warranty = Faq::factory()->create([
    'question' => 'Bảo hành máy nén điều hòa bao lâu?',
    'answer' => 'Máy nén được bảo hành theo chính sách từng hãng, thường từ 5 đến 10 năm khi lắp đúng quy cách.',
    'sort_order' => 2,
    'is_global' => true,
]);
$publish($warranty, $reviewer);

for ($i = 1; $i <= 13; $i++) {
    $row = Faq::factory()->create([
        'question' => 'Câu hỏi công khai số '.$i.' về lắp đặt điều hòa?',
        'answer' => 'Hướng dẫn lắp đặt số '.$i.' đã được kiểm tra.',
        'sort_order' => 10 + $i,
        'is_global' => true,
    ]);
    $publish($row, $reviewer);
}

$draft = Faq::factory()->create([
    'question' => 'Bản nháp FAQ không được công khai',
    'answer' => 'Nội dung nháp không xuất hiện trên /faq.',
    'sort_order' => 99,
]);
if ($draft->status !== 'draft') {
    throw new RuntimeException('FAQ create must force draft status.');
}

echo "FAQ isolated seed completed. published=".Faq::published()->count()." draft_id={$draft->id}\n";

$bulkEditor = User::factory()->create([
    'email' => 'faq-bulk@example.test',
    'password' => Hash::make('faq-browser-password'),
    'is_active' => true,
]);
$bulkEditor->givePermissionTo(['faq.view', 'faq.edit', 'faq.publish']);
for ($number = 1; $number <= 30; $number++) {
    Faq::factory()->create([
        'question' => 'FAQ quản trị hàng loạt '.$number,
        'answer' => 'Câu trả lời kiểm thử hàng loạt '.$number,
        'group' => 'bulk-browser',
        'is_active' => false,
        'evidence' => ['verified' => true, 'sources' => [['label' => 'Nguồn fixture đã xác minh']]],
    ]);
}
