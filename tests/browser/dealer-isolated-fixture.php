<?php

use App\Models\AdministrativeUnit;
use App\Models\AiProvider;
use App\Models\Dealer;
use App\Models\User;
use App\Services\Settings\SettingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.sqlite.database');
$sqliteName = basename($database);
if (! app()->environment('testing')
    || config('database.default') !== 'sqlite'
    || ! str_starts_with($sqliteName, 'dealer-browser-isolated-')
    || ! str_ends_with($sqliteName, '.sqlite')) {
    throw new RuntimeException('Refusing Dealer browser fixture on a non-isolated database: '.$database);
}

$mode = $argv[1] ?? 'setup';
$path = storage_path('framework/testing/dealer-browser-fixture.json');

if ($mode === 'snapshot') {
    $state = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    $state['dealers'] = Dealer::query()->get(['id', 'code', 'name', 'slug', 'is_active', 'logo', 'cover_image', 'address_line'])->all();
    echo json_encode($state, JSON_UNESCAPED_UNICODE);
    exit;
}

$province = AdministrativeUnit::firstOrCreate(
    ['scheme' => 'current', 'dataset_version' => config('dealers.current_version'), 'kind' => 'province', 'code' => '99'],
    ['name' => 'Tỉnh Thử', 'full_name' => 'Tỉnh Thử Browser', 'slug' => 'tinh-thu-browser']
);
$ward = AdministrativeUnit::firstOrCreate(
    ['scheme' => 'current', 'dataset_version' => config('dealers.current_version'), 'kind' => 'ward', 'code' => '99001', 'parent_id' => $province->id],
    ['name' => 'Xã Thử', 'full_name' => 'Xã Thử Browser', 'slug' => 'xa-thu-browser']
);

$password = 'DealerBrowser!'.substr(hash('sha256', 'dealer-browser-local'), 0, 12);
$email = 'dealer-browser@example.test';
$user = User::query()->updateOrCreate(
    ['email' => $email],
    ['name' => 'Dealer Browser Admin', 'password' => Hash::make($password), 'is_active' => true]
);
$user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));

AiProvider::query()->update(['status' => 'inactive']);
$settings = app(SettingService::class);
$settings->set('mail.mailer', 'array');
$settings->set('dealer_onboarding.ai_generate_seo_enabled', true, type: 'boolean');
$settings->set('dealer_onboarding.auto_generate_code', true, type: 'boolean');
$settings->set('dealer_onboarding.auto_generate_slug', true, type: 'boolean');
$settings->set('dealer_onboarding.logo_default_mode', 'INITIALS_LOGO');
$settings->set('dealer_onboarding.random_cover_enabled', true, type: 'boolean');

$payload = [
    'email' => $email,
    'password' => $password,
    'province_id' => $province->id,
    'ward_id' => $ward->id,
    'province_label' => $province->full_name,
    'ward_label' => $ward->full_name,
    'sqlite' => $sqliteName,
];
file_put_contents($path, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo json_encode($payload, JSON_UNESCAPED_UNICODE)."\n";
