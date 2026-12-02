<?php

use App\Models\DataExportJob;
use App\Models\Product;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Spatie\Permission\Models\Role;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_contains(config('database.connections.sqlite.database'), 'browser-isolated.sqlite')) {
    throw new RuntimeException('Isolated browser SQLite required.');
}
$mode = $argv[1] ?? 'setup';
$statePath = storage_path('framework/testing/export-selection-fixture.json');
if ($mode === 'setup') {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('super_admin', 'web'));
    $password = bin2hex(random_bytes(20));
    $user->update(['password' => Illuminate\Support\Facades\Hash::make($password)]);
    $products = Product::factory()->count(372)->create([
        'name' => 'E2EExportSelection', 'technical_capacity_btu' => 11900, 'marketing_capacity_btu' => 12000,
    ]);
    $state = ['user_id' => $user->id, 'email' => $user->email, 'password' => $password, 'ids' => $products->modelKeys()];
    file_put_contents($statePath, json_encode($state));
    echo json_encode($state);
} elseif ($mode === 'snapshot') {
    $state = json_decode(file_get_contents($statePath), true);
    $jobs = DataExportJob::where('created_by', $state['user_id'])->orderBy('id')->get();
    echo json_encode(['jobs' => $jobs->map(fn ($job) => ['status' => $job->status, 'rows' => $job->total_rows,
        'ids' => $job->selected_ids_json])->all()]);
} elseif ($mode === 'cleanup' && is_file($statePath)) {
    $state = json_decode(file_get_contents($statePath), true);
    foreach (DataExportJob::where('created_by', $state['user_id'])->get() as $job) {
        if ($job->file_path) Illuminate\Support\Facades\Storage::disk('local')->delete($job->file_path);
        $job->delete();
    }
    Product::withTrashed()->whereIn('id', $state['ids'])->forceDelete();
    User::whereKey($state['user_id'])->delete();
    unlink($statePath);
    echo '{"cleaned":true}';
}
