<?php

use App\Models\AiProductDraft;
use App\Models\AiProductJobItem;
use App\Models\AiProvider;
use App\Models\Brand;
use App\Models\MediaFile;
use App\Models\Post;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\QueueWorkerHeartbeat;
use App\Models\User;
use App\Services\AI\AIWorkerDesiredStateService;
use App\Services\AI\PostAiWorkflowService;
use App\Services\AI\ProductAiApplyReadiness;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || basename(config('database.connections.sqlite.database')) !== 'product-data-governance-browser-isolated.sqlite') {
    throw new RuntimeException('Isolated browser database required.');
}
$statePath = storage_path('framework/testing/content-studio-state.json');
if (($argv[1] ?? 'setup') === 'snapshot') {
    $state = json_decode(file_get_contents($statePath), true);
    $job = app(PostAiWorkflowService::class)->latestForPost($state['post']);
    $draft = AiProductDraft::where('product_id', $state['product'])->latest('id')->first();
    $product = Product::findOrFail($state['product']);
    $readiness = $draft ? app(ProductAiApplyReadiness::class)->resolve($draft) : null;
    echo json_encode(['job' => $job?->only(['id', 'status', 'output_draft', 'output_meta']),
        'draft' => $draft?->only(['approval_status', 'normalized_output_json', 'token_usage_json']),
        'product_job' => AiProductJobItem::where('product_id', $product->id)->latest('id')->first()?->only(['status', 'failed_reason', 'error_message']),
        'confirmation' => $readiness['confirmation'] ?? null,
        'product' => $product->only(['long_description', 'model_code', 'sku', 'btu', 'brand_id', 'product_category_id', 'specs_json',
            'seo_title', 'seo_description', 'merchant_title', 'merchant_description'])
            + ['faq_ids' => $product->faqs()->pluck('faqs.id')->all(), 'tag_ids' => $product->tags()->pluck('tags.id')->all()],
        'post' => Post::findOrFail($state['post'])->only(['content', 'status'])]);
    exit;
}
$user = User::findOrFail(1);
$password = bin2hex(random_bytes(12));
$user->update(['password' => Hash::make($password)]);
$user->assignRole(Role::findOrCreate('super_admin', 'web'));
// Simulated runtime evidence in the isolated browser DB; no process is started.
file_put_contents(app(AIWorkerDesiredStateService::class)->statePath(),
    json_encode(['desired_state' => 'ENABLED', 'changed_by' => 'isolated-fixture', 'changed_at' => now()->toIso8601String()]));
QueueWorkerHeartbeat::updateOrCreate(['worker_name' => 'queue-worker', 'hostname' => 'isolated-fixture'], [
    'queue' => config('ai.governed_queue'), 'hostname' => 'isolated-fixture', 'last_seen_at' => now(), 'status' => 'running']);
AiProvider::query()->update(['status' => 'inactive']);
$provider = AiProvider::create(['name' => 'Studio fixture', 'provider' => 'custom', 'model' => 'fake-content-studio',
    'api_key' => 'fixture', 'status' => 'active', 'priority' => 'primary', 'weight' => 1,
    'capabilities_json' => ['text', 'structured', 'rewrite'], 'supports_json_mode' => true]);
$path = 'studio-browser/'.bin2hex(random_bytes(8)).'.png';
$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aN0AAAAASUVORK5CYII=');
Storage::disk('public')->put($path, $bytes);
$category = ProductCategory::factory()->create(['technical_schema_status' => 'active',
    'technical_schema_json' => ['fields' => [['key' => 'btu', 'label' => 'BTU', 'type' => 'number']]]]);
$product = Product::factory()->create(['main_image' => $path, 'long_description' => '',
    'is_active' => true, 'brand_id' => Brand::where('is_active', true)->firstOrFail()->id,
    'product_category_id' => $category->id]);
MediaFile::create(['disk' => 'public', 'path' => $path, 'mime_type' => 'image/png', 'size' => strlen($bytes),
    'original_name' => 'Studio Product', 'source_type' => Product::class, 'source_id' => $product->id,
    'content_evidence_json' => ['permission' => 'owned', 'classification' => 'product_photo', 'identity_status' => 'verified',
        'brand_id' => $product->brand_id, 'model_code' => $product->model_code, 'sku' => $product->sku,
        'sha256' => hash('sha256', $bytes), 'unit_role' => 'indoor']]);
$post = Post::factory()->create(['title' => 'Content Studio browser', 'status' => 'draft', 'content' => '']);
$state = ['email' => $user->email, 'password' => $password, 'post' => $post->id, 'product' => $product->id, 'model' => $product->model_code];
file_put_contents($statePath, json_encode($state));
echo json_encode($state);
