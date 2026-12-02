<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSiteSettings;
use App\Filament\Pages\R2SyncManager;
use App\Models\User;
use App\Services\Media\R2ConnectionService;
use App\Services\Media\MediaDiskService;
use App\Models\R2SyncJob;
use App\Models\R2SyncItem;
use App\Models\MediaFile;
use App\Models\Product;
use App\Jobs\SyncR2MediaJob;
use App\Services\Media\R2SyncService;
use App\Services\Media\R2ObjectWriter;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use App\Services\Media\MediaUrlReplaceService;
use App\Services\Settings\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use App\Models\SiteSetting;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class R2ConsistencyRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_test_uses_the_same_r2_diagnostic_as_media(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        $this->mock(R2ConnectionService::class, function ($mock): void {
            $mock->shouldReceive('testConnection')->twice()->andReturn(['success' => false, 'message' => 'R2_CONFIG_MISSING']);
            $mock->shouldReceive('configurationStatus')->zeroOrMoreTimes()->andReturn([
                'enabled' => false,
                'configured' => false,
                'valid' => false,
                'code' => 'R2_DISABLED',
                'checks' => ['public_cdn' => 'not_configured', 'bucket_access' => 'not_tested'],
            ]);
        });
        Livewire::actingAs($user)->test(ManageSiteSettings::class)->callAction('test_r2');
        Livewire::actingAs($user)->test(R2SyncManager::class)->callAction('test_r2');
    }

    public function test_scan_progress_reports_scanned_files_instead_of_upload_success(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        R2SyncJob::create([
            'name' => 'scan', 'mode' => 'scan_only', 'status' => 'completed',
            'total_files' => 5, 'skipped_files' => 2, 'synced_files' => 0, 'failed_files' => 0,
        ]);

        Livewire::actingAs($user)->test(R2SyncManager::class)
            ->assertSee('Đã quét: 5/5')
            ->assertSee('Tìm thấy: 5')
            ->assertSee('Bỏ qua trùng lặp: 2');
    }

    public function test_invalid_r2_configuration_is_rejected_by_upload_disk_and_diagnostic(): void
    {
        $settings = app(SettingService::class);
        $settings->set('r2_enabled', true, 'r2_storage', type: 'boolean');
        $settings->set('r2_access_key_id', str_repeat('a', 32), 'r2_storage');
        $settings->set('r2_secret_access_key', str_repeat('s', 64), 'r2_storage');
        $settings->set('r2_bucket', 'test-bucket', 'r2_storage');
        $settings->set('r2_endpoint', 'http://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', 'r2_storage');

        $this->assertSame('R2_ENDPOINT_INVALID', app(R2ConnectionService::class)->configurationStatus()['code']);
        $this->assertFalse(app(MediaDiskService::class)->r2ConfigValid());
        $this->assertSame('public', app(MediaDiskService::class)->getUploadDisk());
        $result = app(R2ConnectionService::class)->testConnection();
        $this->assertFalse($result['success']);
        $this->assertSame('R2_ENDPOINT_INVALID', $result['code']);
    }

    public function test_filesystem_disk_refresh_uses_database_settings_over_cached_disk_values(): void
    {
        config(['filesystems.disks.r2' => [
            'driver' => 's3',
            'key' => str_repeat('x', 32),
            'secret' => str_repeat('y', 64),
            'region' => 'auto',
            'bucket' => 'stale-bucket',
            'endpoint' => 'https://'.str_repeat('b', 32).'.r2.cloudflarestorage.com',
            'url' => 'https://old-cdn.example.test',
            'use_path_style_endpoint' => true,
            'throw' => true,
        ]]);
        Storage::forgetDisk('r2');
        Storage::disk('r2');

        $settings = app(SettingService::class);
        $settings->set('r2_enabled', true, 'r2_storage', type: 'boolean');
        $settings->set('r2_access_key_id', str_repeat('a', 32), 'r2_storage', encrypted: true);
        $settings->set('r2_secret_access_key', str_repeat('s', 64), 'r2_storage', encrypted: true);
        $settings->set('r2_bucket', 'canonical-bucket', 'r2_storage');
        $settings->set('r2_endpoint', 'https://'.str_repeat('c', 32).'.r2.cloudflarestorage.com', 'r2_storage');
        $settings->set('r2_public_url', 'https://cdn.example.test', 'r2_storage');

        $this->assertSame('stale-bucket', Storage::disk('r2')->getConfig()['bucket']);
        $this->assertSame('r2', app(MediaDiskService::class)->getUploadDisk());
        app(R2ConnectionService::class)->getDisk();
        $adapter = Storage::disk('r2');

        $this->assertSame('canonical-bucket', $adapter->getConfig()['bucket']);
        $this->assertSame(str_repeat('c', 32).'.r2.cloudflarestorage.com', $adapter->getClient()->getEndpoint()->getHost());
        $this->assertSame('r2', config('filesystems.default'));
        $this->assertSame('r2', config('filament.default_filesystem_disk'));
    }

    public function test_media_upload_refreshes_stale_filesystem_configuration_only_on_write(): void
    {
        Storage::fake('r2');
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldReceive('configurationStatus')->twice()->andReturn([
            'enabled' => true,
            'configured' => true,
            'valid' => true,
            'code' => 'R2_CONFIGURATION_VALID',
            'checks' => ['public_cdn' => 'configured_not_tested'],
        ]);
        $connection->shouldReceive('refreshFilesystemConfiguration')->once()->with(reloadSettings: true);
        $service = new MediaDiskService(app(SettingService::class), $connection);
        $upload = \Illuminate\Http\UploadedFile::fake()->image('queued-upload.jpg');

        $path = $service->putUploadedFile($upload, 'products');

        $this->assertSame('r2', $service->getUploadDisk());
        Storage::disk('r2')->assertExists($path);
    }

    public function test_disabling_r2_falls_back_to_local_even_when_environment_defaults_are_r2(): void
    {
        config([
            'filesystems.default' => 'r2',
            'media.disk' => 'r2',
            'filament.default_filesystem_disk' => 'r2',
        ]);
        app()->forgetInstance('r2.base_filesystem_default');
        app()->forgetInstance('r2.base_filament_filesystem_default');
        app(SettingService::class)->set('r2_enabled', false, 'r2_storage', type: 'boolean');

        app(R2ConnectionService::class)->refreshFilesystemConfiguration();

        $this->assertSame('public', config('filesystems.default'));
        $this->assertSame('public', config('filament.default_filesystem_disk'));
    }

    public function test_unrelated_settings_save_preserves_encrypted_r2_credentials(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        $settings = app(SettingService::class);
        $settings->set('r2_access_key_id', 'old-access-key-123', 'r2_storage', true);
        $settings->set('r2_secret_access_key', 'old-secret-key-456', 'r2_storage', true);
        $component = Livewire::actingAs($user)->test(ManageSiteSettings::class);
        $this->assertArrayNotHasKey('r2_storage__r2_access_key_id', $component->instance()->data);
        $this->assertArrayNotHasKey('r2_storage__r2_secret_access_key', $component->instance()->data);

        // Simulate another admin rotating credentials after this form was mounted.
        $settings->set('r2_access_key_id', 'new-access-key-789', 'r2_storage', true);
        $settings->set('r2_secret_access_key', 'new-secret-key-012', 'r2_storage', true);
        $rawBefore = SiteSetting::where('group', 'r2_storage')->whereIn('key', ['r2_access_key_id', 'r2_secret_access_key'])->orderBy('key')->pluck('value')->all();

        $component
            ->set('data.display__homepage_dealers_mode', 'auto')
            ->set('data.display__homepage_dealers_limit', '4')
            ->set('data.display__homepage_dealers_radius_km', '20')
            ->set('data.display__dealer_card_style', 'standard')
            ->set('data.display__dealer_brand_style', 'logo_name')
            ->set('data.display__dealer_product_line_style', 'icon_badge')
            ->set('data.display__dealer_service_style', 'icon_badge')
            ->set('data.mail__mail_provider', 'smtp')
            ->set('data.general__site_name', 'R2 credential preservation')
            ->call('saveSettings')
            ->assertHasNoErrors();

        $rawAfter = SiteSetting::where('group', 'r2_storage')->whereIn('key', ['r2_access_key_id', 'r2_secret_access_key'])->orderBy('key')->pluck('value')->all();
        $this->assertSame($rawBefore, $rawAfter);
        $this->assertSame('new-access-key-789', $settings->get('r2_storage.r2_access_key_id'));
        $this->assertSame('new-secret-key-012', $settings->get('r2_storage.r2_secret_access_key'));
    }

    public function test_r2_credential_action_encrypts_a_new_pair_without_exposing_it_in_form_state(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        $settings = app(SettingService::class);
        $settings->set('r2_access_key_id', 'previous-access-key', 'r2_storage', true);
        $settings->set('r2_secret_access_key', 'previous-secret-key', 'r2_storage', true);

        Livewire::actingAs($user)->test(ManageSiteSettings::class)
            ->assertDontSee('previous-access-key')
            ->assertDontSee('previous-secret-key')
            ->callAction('edit_r2_credentials', [
                'access_key_id' => 'replacement-access-987',
                'secret_access_key' => 'replacement-secret-654',
                'verify_bucket_access' => false,
            ])
            ->assertHasNoErrors();

        $access = SiteSetting::where('group', 'r2_storage')->where('key', 'r2_access_key_id')->firstOrFail();
        $secret = SiteSetting::where('group', 'r2_storage')->where('key', 'r2_secret_access_key')->firstOrFail();
        $this->assertTrue($access->is_encrypted);
        $this->assertTrue($secret->is_encrypted);
        $this->assertNotSame('replacement-access-987', $access->value);
        $this->assertNotSame('replacement-secret-654', $secret->value);
        $this->assertSame('replacement-access-987', $settings->get('r2_storage.r2_access_key_id'));
        $this->assertSame('replacement-secret-654', $settings->get('r2_storage.r2_secret_access_key'));
    }

    public function test_failed_candidate_connection_does_not_replace_saved_credentials(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        $settings = app(SettingService::class);
        $settings->set('r2_access_key_id', 'kept-access-key', 'r2_storage', true);
        $settings->set('r2_secret_access_key', 'kept-secret-key', 'r2_storage', true);
        $this->mock(R2ConnectionService::class, function ($mock): void {
            $mock->shouldReceive('testConnectionWithCredentials')->once()->andReturn([
                'success' => false,
                'code' => 'R2_CREDENTIAL_INVALID',
                'message' => 'Cloudflare rejected the candidate credential.',
            ]);
            $mock->shouldReceive('configurationStatus')->zeroOrMoreTimes()->andReturn([
                'enabled' => false,
                'configured' => false,
                'valid' => false,
                'code' => 'R2_DISABLED',
                'checks' => ['public_cdn' => 'not_configured', 'bucket_access' => 'not_tested'],
            ]);
        });

        Livewire::actingAs($user)->test(ManageSiteSettings::class)
            ->callAction('edit_r2_credentials', [
                'access_key_id' => 'candidate-access',
                'secret_access_key' => 'candidate-secret',
                'verify_bucket_access' => true,
            ]);

        $this->assertSame('kept-access-key', $settings->get('r2_storage.r2_access_key_id'));
        $this->assertSame('kept-secret-key', $settings->get('r2_storage.r2_secret_access_key'));
    }

    public function test_credentials_can_be_cleared_only_when_r2_is_disabled(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        $settings = app(SettingService::class);
        $settings->set('r2_enabled', false, 'r2_storage', type: 'boolean');
        $settings->set('r2_access_key_id', 'clear-access-key', 'r2_storage', true);
        $settings->set('r2_secret_access_key', 'clear-secret-key', 'r2_storage', true);

        Livewire::actingAs($user)->test(ManageSiteSettings::class)
            ->callAction('clear_r2_credentials')
            ->assertHasNoErrors();

        $this->assertSame('', $settings->get('r2_storage.r2_access_key_id'));
        $this->assertSame('', $settings->get('r2_storage.r2_secret_access_key'));
        $this->assertTrue(SiteSetting::where('group', 'r2_storage')->where('key', 'r2_access_key_id')->value('is_encrypted'));
        $this->assertTrue(SiteSetting::where('group', 'r2_storage')->where('key', 'r2_secret_access_key')->value('is_encrypted'));
    }

    public function test_clearing_credentials_is_blocked_while_r2_is_enabled(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        $settings = app(SettingService::class);
        $settings->set('r2_enabled', true, 'r2_storage', type: 'boolean');
        $settings->set('r2_access_key_id', 'keep-access-key', 'r2_storage', true);
        $settings->set('r2_secret_access_key', 'keep-secret-key', 'r2_storage', true);

        Livewire::actingAs($user)->test(ManageSiteSettings::class)
            ->callAction('clear_r2_credentials')
            ->assertHasNoErrors();

        $this->assertSame('keep-access-key', $settings->get('r2_storage.r2_access_key_id'));
        $this->assertSame('keep-secret-key', $settings->get('r2_storage.r2_secret_access_key'));
    }

    public function test_media_url_encodes_unicode_keys_and_does_not_duplicate_default_prefix(): void
    {
        $settings = app(SettingService::class);
        $settings->set('r2_enabled', true, 'r2_storage', type: 'boolean');
        $settings->set('r2_public_url', 'https://cdn.example.test/uploads', 'r2_storage');
        $settings->set('r2_default_folder', 'uploads', 'r2_storage');
        Storage::fake('r2');
        Cache::forget('media_r2_object_key_v3_'.md5('products/a b-é.webp'));
        Storage::disk('r2')->put('uploads/products/a b-é.webp', 'image');

        $expected = 'https://cdn.example.test/uploads/products/a%20b-%C3%A9.webp';
        $this->assertSame($expected, media_url('products/a b-é.webp'));
        $this->assertSame($expected, app(R2ConnectionService::class)->publicUrlForKey('uploads/products/a b-é.webp'));
        $this->assertSame('uploads/products/a b-é.webp', app(R2SyncService::class)->buildR2Key('uploads/products/a b-é.webp'));
        $this->assertSame('uploads/products/another.webp', app(R2SyncService::class)->buildR2Key('products/another.webp'));
    }

    public function test_scan_includes_local_media_types_and_excludes_archive_payloads(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('banners/hero.mp4', 'video');
        Storage::disk('public')->put('products/catalog.pdf', 'document');
        Storage::disk('public')->put('private/import.zip', 'archive');
        app(SettingService::class)->set('r2_default_folder', 'uploads', 'r2_storage');
        $job = R2SyncJob::create(['name' => 'scan', 'mode' => 'scan_only', 'status' => 'pending']);

        app(R2SyncService::class)->scanLocalMedia($job);

        $this->assertSame('completed', $job->fresh()->status);
        $this->assertSame(2, $job->fresh()->total_files);
        $this->assertDatabaseHas('r2_sync_items', [
            'r2_sync_job_id' => $job->id,
            'local_path' => 'banners/hero.mp4',
            'r2_key' => 'uploads/banners/hero.mp4',
            'status' => 'scanned',
        ]);
        $this->assertDatabaseHas('r2_sync_items', [
            'r2_sync_job_id' => $job->id,
            'local_path' => 'products/catalog.pdf',
            'r2_key' => 'uploads/products/catalog.pdf',
            'status' => 'scanned',
        ]);
        $this->assertDatabaseMissing('r2_sync_items', [
            'r2_sync_job_id' => $job->id,
            'local_path' => 'private/import.zip',
        ]);
    }

    public function test_url_replacement_uses_confirmed_object_key_and_counts_skips(): void
    {
        $syncedPath = 'products/a b-é.webp';
        $synced = Product::factory()->create([
            'main_image' => 'https://old.example.test/storage/products/a%20b-%C3%A9.webp',
        ]);
        $escaped = Product::factory()->create([
            'short_description' => '{"image":"https:\/\/old.example.test\/storage\/products\/a%20b-%C3%A9.webp"}',
        ]);
        $untracked = Product::factory()->create([
            'main_image' => 'https://old.example.test/storage/products/not-synced.jpg',
        ]);
        MediaFile::create([
            'path' => $syncedPath,
            'disk' => 'r2',
            'is_synced_to_r2' => true,
            'r2_key' => 'uploads/'.$syncedPath,
        ]);
        $job = R2SyncJob::create([
            'name' => 'URL replace test',
            'mode' => 'replace_urls_only',
            'status' => 'replacing',
            'dry_run' => false,
            'old_base_urls' => ['/storage'],
            'new_base_url' => 'https://cdn.example.test/uploads',
        ]);

        app(MediaUrlReplaceService::class)->replaceUrls($job);

        $this->assertSame('https://cdn.example.test/uploads/products/a%20b-%C3%A9.webp', $synced->fresh()->main_image);
        $this->assertSame(
            '{"image":"https:\/\/cdn.example.test\/uploads\/products\/a%20b-%C3%A9.webp"}',
            $escaped->fresh()->short_description,
        );
        $this->assertSame('https://old.example.test/storage/products/not-synced.jpg', $untracked->fresh()->main_image);
        $this->assertSame('completed_with_errors', $job->fresh()->status);
        $this->assertSame(2, $job->fresh()->replaced_occurrences);
        $this->assertSame(1, $job->fresh()->skipped_files);
    }

    public function test_sync_reports_partial_conflicts_and_applies_delete_local_only_after_verify(): void
    {
        Storage::fake('public');
        Storage::fake('remote-test');
        Storage::disk('public')->put('one.txt', 'local');
        Storage::disk('public')->put('two.txt', 'second');
        Storage::disk('remote-test')->put('one.txt', 'different');
        $remote = Storage::disk('remote-test');
        $disk = \Mockery::mock(\Illuminate\Filesystem\AwsS3V3Adapter::class);
        $disk->shouldReceive('fileExists')->andReturnUsing(fn ($path) => $remote->exists($path));
        $disk->shouldReceive('readStream')->andReturnUsing(fn ($path) => $remote->readStream($path));
        $writer = $this->mock(R2ObjectWriter::class);
        $writer->shouldReceive('createIfAbsent')->once()->andReturnUsing(function ($disk, $path, $stream) use ($remote): bool {
            return $remote->writeStream($path, $stream);
        });
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldReceive('getDisk')->once()->andReturn($disk);
        $connection->shouldReceive('publicUrlForKey')->once()->with('two.txt')->andReturn('https://cdn.example.test/two.txt');
        $settings = app(SettingService::class);
        $settings->set('r2_storage.r2_sync_enabled', true);
        $settings->set('r2_storage.r2_sync_delete_local_after_upload', true);
        $settings->set('r2_storage.r2_public_url', 'https://cdn.example.test');
        Http::fake(['https://cdn.example.test/two.txt' => Http::response('second', 200)]);
        $job = R2SyncJob::create(['name' => 'test', 'mode' => 'upload_only', 'status' => 'pending', 'total_files' => 2]);
        foreach (['one.txt', 'two.txt'] as $path) R2SyncItem::create(['r2_sync_job_id' => $job->id, 'local_path' => $path, 'r2_key' => $path, 'status' => 'pending', 'action' => 'upload']);

        (new SyncR2MediaJob($job->id))->handle($connection, app(R2SyncService::class), $settings);

        $this->assertSame('completed_with_errors', $job->fresh()->status);
        $this->assertSame(1, $job->fresh()->synced_files);
        $this->assertSame(1, $job->fresh()->failed_files);
        $this->assertSame('different', $remote->get('one.txt'));
        $this->assertSame('second', $remote->get('two.txt'));
        $this->assertTrue(Storage::disk('public')->exists('one.txt'));
        $this->assertFalse(Storage::disk('public')->exists('two.txt'), 'An explicitly enabled delete-local policy runs only after remote verification and metadata commit.');
        $this->assertDatabaseHas('r2_sync_items', [
            'local_path' => 'one.txt', 'status' => 'failed', 'error_code' => 'R2_OBJECT_CONFLICT',
            'operation' => 'r2_compare', 'attempt_count' => 1,
        ]);
        $this->assertDatabaseHas('r2_sync_items', [
            'local_path' => 'two.txt', 'status' => 'uploaded', 'error_code' => null,
            'operation' => 'local_delete', 'attempt_count' => 1,
        ]);
        $this->assertDatabaseMissing('media_files', ['path' => 'one.txt', 'is_synced_to_r2' => true]);
        $this->assertDatabaseHas('media_files', ['path' => 'two.txt', 'is_synced_to_r2' => true]);
    }

    public function test_sync_with_all_files_failed_stays_failed_after_all_files_are_processed(): void
    {
        Storage::fake('public');
        $disk = Storage::fake('remote-test');
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldReceive('getDisk')->once()->andReturn($disk);
        $settings = app(SettingService::class);
        $settings->set('r2_storage.r2_sync_enabled', true);
        $job = R2SyncJob::create(['name' => 'all failed', 'mode' => 'upload_only', 'status' => 'syncing', 'total_files' => 3]);
        foreach (['missing-one.jpg', 'missing-two.jpg', 'missing-three.jpg'] as $path) {
            R2SyncItem::create([
                'r2_sync_job_id' => $job->id, 'local_path' => $path,
                'r2_key' => $path, 'status' => 'pending', 'action' => 'upload',
            ]);
        }

        (new SyncR2MediaJob($job->id))->handle($connection, app(R2SyncService::class), $settings);

        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertSame(3, $job->failed_files);
        $this->assertSame(0, $job->synced_files);
        $this->assertSame(3, $job->failed_files + $job->synced_files + $job->skipped_files);
        $this->assertSame(3, R2SyncItem::where('r2_sync_job_id', $job->id)->where('error_code', 'LOCAL_FILE_MISSING')->count());
    }

    public function test_retry_reuses_a_matching_remote_object_without_overwriting_it(): void
    {
        Storage::fake('public');
        Storage::fake('remote-test');
        Storage::disk('public')->put('retry.jpg', 'verified content');
        Storage::disk('remote-test')->put('retry.jpg', 'verified content');
        $remote = Storage::disk('remote-test');
        $disk = \Mockery::mock(\Illuminate\Filesystem\AwsS3V3Adapter::class);
        $disk->shouldReceive('fileExists')->andReturnUsing(fn ($path) => $remote->exists($path));
        $disk->shouldReceive('readStream')->andReturnUsing(fn ($path) => $remote->readStream($path));
        $writer = $this->mock(R2ObjectWriter::class);
        $writer->shouldNotReceive('createIfAbsent');
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldReceive('getDisk')->once()->andReturn($disk);
        $connection->shouldReceive('publicUrlForKey')->once()->with('retry.jpg')->andReturn('https://cdn.example.test/retry.jpg');
        $settings = app(SettingService::class);
        $settings->set('r2_storage.r2_sync_enabled', true);
        $settings->set('r2_storage.r2_public_url', 'https://cdn.example.test');
        $job = R2SyncJob::create(['name' => 'retry', 'mode' => 'upload_only', 'status' => 'syncing', 'total_files' => 1]);
        $item = R2SyncItem::create([
            'r2_sync_job_id' => $job->id, 'local_path' => 'retry.jpg',
            'r2_key' => 'retry.jpg', 'status' => 'pending', 'action' => 'upload',
            'attempt_count' => 1, 'error_code' => 'R2_NETWORK_TIMEOUT',
        ]);

        (new SyncR2MediaJob($job->id))->handle($connection, app(R2SyncService::class), $settings);

        $this->assertSame('completed', $job->fresh()->status);
        $this->assertSame(1, $job->fresh()->synced_files);
        $this->assertSame(2, $item->fresh()->attempt_count);
        $this->assertSame('verified content', $remote->get('retry.jpg'));
    }

    public function test_failed_cdn_readback_keeps_local_copy_and_does_not_mark_media_synced(): void
    {
        Storage::fake('public');
        Storage::fake('remote-test');
        Storage::disk('public')->put('cdn.jpg', 'original');
        Storage::disk('remote-test')->put('cdn.jpg', 'original');
        Http::fake(['https://cdn.example.test/cdn.jpg' => Http::response('denied', 403)]);
        $remote = Storage::disk('remote-test');
        $disk = \Mockery::mock(\Illuminate\Filesystem\AwsS3V3Adapter::class);
        $disk->shouldReceive('fileExists')->andReturnUsing(fn ($path) => $remote->exists($path));
        $disk->shouldReceive('readStream')->andReturnUsing(fn ($path) => $remote->readStream($path));
        $writer = $this->mock(R2ObjectWriter::class);
        $writer->shouldNotReceive('createIfAbsent');
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldReceive('getDisk')->once()->andReturn($disk);
        $connection->shouldReceive('publicUrlForKey')->once()->with('cdn.jpg')->andReturn('https://cdn.example.test/cdn.jpg');
        $settings = app(SettingService::class);
        $settings->set('r2_storage.r2_sync_enabled', true);
        $settings->set('r2_storage.r2_sync_delete_local_after_upload', true);
        $job = R2SyncJob::create(['name' => 'cdn check', 'mode' => 'upload_only', 'status' => 'pending', 'total_files' => 1]);
        R2SyncItem::create([
            'r2_sync_job_id' => $job->id, 'local_path' => 'cdn.jpg',
            'r2_key' => 'cdn.jpg', 'status' => 'pending', 'action' => 'upload',
        ]);

        (new SyncR2MediaJob($job->id))->handle($connection, app(R2SyncService::class), $settings);

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertTrue(Storage::disk('public')->exists('cdn.jpg'));
        $this->assertDatabaseMissing('media_files', ['path' => 'cdn.jpg', 'is_synced_to_r2' => true]);
        $this->assertDatabaseHas('r2_sync_items', [
            'local_path' => 'cdn.jpg', 'status' => 'failed',
            'operation' => 'cdn_verify', 'error_code' => 'R2_CDN_VERIFY_FAILED',
        ]);
    }

    public function test_conditional_put_sends_if_none_match_and_preserves_existing_object(): void
    {
        $client = \Mockery::mock(S3Client::class);
        $disk = \Mockery::mock(\Illuminate\Filesystem\AwsS3V3Adapter::class);
        $disk->shouldReceive('getConfig')->twice()->andReturn(['bucket' => 'isolated-test-bucket']);
        $disk->shouldReceive('getClient')->twice()->andReturn($client);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'fixture');
        rewind($stream);
        $client->shouldReceive('putObject')->once()->with(\Mockery::on(function (array $request) use ($stream): bool {
            return $request['Bucket'] === 'isolated-test-bucket'
                && $request['Key'] === 'test/fixture.txt'
                && $request['IfNoneMatch'] === '*'
                && $request['Body'] === $stream
                && $request['ContentType'] === 'text/plain';
        }))->andReturn(new Result);
        $client->shouldReceive('putObject')->once()->andThrow(new AwsException(
            'precondition failed', new Command('PutObject'), [
                'response' => new Response(412),
                'code' => 'PreconditionFailed',
            ],
        ));

        try {
            $writer = app(R2ObjectWriter::class);
            $this->assertTrue($writer->createIfAbsent($disk, 'test/fixture.txt', $stream, 'text/plain'));
            rewind($stream);
            $this->assertFalse($writer->createIfAbsent($disk, 'test/fixture.txt', $stream));
        } finally {
            fclose($stream);
        }
    }

    public function test_concurrent_object_at_missing_key_is_compared_without_overwrite(): void
    {
        Storage::fake('public');
        Storage::fake('remote-test');
        Storage::disk('public')->put('race.jpg', 'local content');
        $remote = Storage::disk('remote-test');
        $disk = \Mockery::mock(\Illuminate\Filesystem\AwsS3V3Adapter::class);
        $disk->shouldReceive('fileExists')->andReturnUsing(fn ($path) => $remote->exists($path));
        $disk->shouldReceive('readStream')->andReturnUsing(fn ($path) => $remote->readStream($path));
        $writer = $this->mock(R2ObjectWriter::class);
        $writer->shouldReceive('createIfAbsent')->once()->andReturnUsing(function () use ($remote): bool {
            $remote->put('race.jpg', 'concurrent content');
            return false;
        });
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldReceive('getDisk')->once()->andReturn($disk);
        app(SettingService::class)->set('r2_storage.r2_sync_enabled', true);
        $job = R2SyncJob::create(['name' => 'race', 'mode' => 'upload_only', 'status' => 'syncing', 'total_files' => 1]);
        R2SyncItem::create([
            'r2_sync_job_id' => $job->id, 'local_path' => 'race.jpg',
            'r2_key' => 'race.jpg', 'status' => 'pending', 'action' => 'upload',
        ]);

        (new SyncR2MediaJob($job->id))->handle($connection, app(R2SyncService::class), app(SettingService::class));

        $this->assertSame('concurrent content', $remote->get('race.jpg'));
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertDatabaseHas('r2_sync_items', [
            'local_path' => 'race.jpg', 'status' => 'failed',
            'operation' => 'r2_compare', 'error_code' => 'R2_OBJECT_CONFLICT',
        ]);
        $this->assertDatabaseMissing('media_files', ['path' => 'race.jpg', 'is_synced_to_r2' => true]);
        $this->assertTrue(Storage::disk('public')->exists('race.jpg'));
    }

    public function test_disabled_sync_marks_pending_items_failed_without_accessing_remote_storage(): void
    {
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldNotReceive('getDisk');
        $connection->shouldReceive('failureCode')->once()->andReturn('R2_SYNC_DISABLED');
        $job = R2SyncJob::create(['name' => 'disabled', 'mode' => 'upload_only', 'status' => 'pending', 'total_files' => 1]);
        R2SyncItem::create([
            'r2_sync_job_id' => $job->id, 'local_path' => 'waiting.jpg',
            'r2_key' => 'waiting.jpg', 'status' => 'pending', 'action' => 'upload',
        ]);

        (new SyncR2MediaJob($job->id))->handle($connection, app(R2SyncService::class), app(SettingService::class));

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame(1, $job->fresh()->failed_files);
        $this->assertDatabaseHas('r2_sync_items', [
            'local_path' => 'waiting.jpg', 'status' => 'failed', 'error_code' => 'R2_SYNC_DISABLED',
        ]);
    }

    public function test_overlapping_sync_job_fails_clearly_without_marking_its_files_uploaded(): void
    {
        Cache::flush();
        $existingLock = Cache::lock('r2-media-sync', 3660);
        $this->assertTrue($existingLock->get());
        $connection = $this->mock(R2ConnectionService::class);
        $connection->shouldNotReceive('getDisk');
        $job = R2SyncJob::create(['name' => 'overlap', 'mode' => 'upload_only', 'status' => 'syncing', 'total_files' => 1]);
        $item = R2SyncItem::create([
            'r2_sync_job_id' => $job->id, 'local_path' => 'waiting.jpg',
            'r2_key' => 'waiting.jpg', 'status' => 'pending', 'action' => 'upload',
        ]);

        try {
            (new SyncR2MediaJob($job->id))->handle($connection, app(R2SyncService::class), app(SettingService::class));
        } finally {
            $existingLock->release();
        }

        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame('R2_SYNC_ALREADY_RUNNING', $job->fresh()->error_message);
        $this->assertSame('pending', $item->fresh()->status);
        $this->assertSame(0, $job->fresh()->synced_files);
    }
}
