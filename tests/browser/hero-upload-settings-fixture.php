<?php

use App\Models\HeroSlide;
use App\Models\User;
use App\Services\Settings\SettingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || basename(config('database.connections.sqlite.database')) !== 'product-data-governance-browser-isolated.sqlite') {
    throw new RuntimeException('Only isolated browser database is allowed.');
}
$mode = $argv[1] ?? 'setup';
$statePath = storage_path('framework/testing/hero-upload-settings-fixture.json');
if ($mode === 'setup') {
    $user = User::factory()->create();
    $password = bin2hex(random_bytes(20));
    $user->update(['password' => Hash::make($password)]);
    $user->assignRole(Role::findOrCreate('super_admin', 'web'));
    $state = ['user_id' => $user->id, 'email' => $user->email, 'password' => $password];
    file_put_contents($statePath, json_encode($state));
    app(SettingService::class)->set('upload.image_max_size_kb', '5120');
    app(SettingService::class)->set('upload.allowed_image_types', 'image/png');
    echo json_encode($state);
} elseif ($mode === 'snapshot') {
    $slide = HeroSlide::where('title', 'E2E Hero Settings')->latest('id')->first();
    echo json_encode(['count' => HeroSlide::where('title', 'E2E Hero Settings')->count(), 'path' => $slide?->background_image]);
} elseif ($mode === 'cleanup') {
    foreach (HeroSlide::where('title', 'E2E Hero Settings')->get() as $slide) {
        if ($slide->background_image) Storage::disk('public')->delete($slide->background_image);
        $slide->forceDelete();
    }
    $state = json_decode(file_get_contents($statePath), true);
    User::whereKey($state['user_id'])->delete();
    unlink($statePath);
    echo '{"cleaned":true}';
}
