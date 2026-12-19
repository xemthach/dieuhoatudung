<?php

namespace Tests\Feature;

use App\Filament\Pages\DealerCoverLibrary;
use App\Models\MediaFile;
use App\Models\User;
use App\Services\Dealer\DealerMediaService;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Settings\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DealerMediaAutomationTest extends TestCase
{
    use RefreshDatabase;

    private function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aN0AAAAASUVORK5CYII=');
    }

    private function editor(): User
    {
        Permission::firstOrCreate(['name' => 'dealer.edit', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'dealer.create', 'guard_name' => 'web']);
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo(['dealer.edit', 'dealer.create']);
        $this->actingAs($user);

        return $user;
    }

    private function putCover(string $path, array $evidence = []): MediaFile
    {
        Storage::disk('public')->put($path, $this->pngBytes());

        return MediaFile::create([
            'disk' => 'public',
            'path' => $path,
            'mime_type' => 'image/png',
            'size' => strlen($this->pngBytes()),
            'original_name' => basename($path),
            'content_evidence_json' => array_merge([
                'classification' => DealerMediaService::CLASSIFICATION,
                'permission' => 'owned',
                'active' => true,
                'collection' => 'dealer_cover_wallpapers',
                'alt' => basename($path),
                'tags' => [],
                'sha256' => hash('sha256', $this->pngBytes()),
            ], $evidence),
        ]);
    }

    public function test_initials_follow_last_two_rule_from_settings(): void
    {
        $svc = app(DealerMediaService::class);
        $this->assertSame('HB', $svc->initials('Công ty Hòa Bình'));
        $this->assertSame('XY', $svc->initials('xy'));
        $this->assertSame('AB', $svc->initials('abcdef'));
        app(SettingService::class)->set('dealer_onboarding.logo_initials_rule', 'first_two');
        $this->assertSame('CT', app(DealerMediaService::class)->initials('Công ty Hòa Bình'));
    }

    public function test_generate_initials_logo_writes_png_on_fake_disk(): void
    {
        Storage::fake('public');
        $this->assertTrue(function_exists('imagecreatetruecolor'));
        $path = app(DealerMediaService::class)->generateInitialsLogo('Đại lý Alpha');
        Storage::disk('public')->assertExists($path);
        $this->assertSame('image/png', (new \finfo(FILEINFO_MIME_TYPE))->buffer(Storage::disk('public')->get($path)));
        $this->assertStringStartsWith('dealer-onboarding/initials/', $path);
    }

    public function test_project_default_logo_uses_onboarding_then_branding_when_file_exists(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('branding/site.png', $this->pngBytes());
        app(SettingService::class)->set('branding.logo_image', 'branding/site.png');
        $this->assertSame('branding/site.png', app(DealerMediaService::class)->projectDefaultLogo());
        Storage::disk('public')->put('branding/project.png', $this->pngBytes());
        app(SettingService::class)->set('dealer_onboarding.default_logo', 'branding/project.png');
        $this->assertSame('branding/project.png', app(DealerMediaService::class)->projectDefaultLogo());
    }

    public function test_cover_options_skip_inactive_unlicensed_missing_and_choose_uses_pool(): void
    {
        Storage::fake('public');
        $this->putCover('covers/a.png');
        $this->putCover('covers/b.png');
        $this->putCover('covers/inactive.png', ['active' => false]);
        $this->putCover('covers/nolicense.png', ['permission' => 'unknown']);
        MediaFile::create([
            'disk' => 'public', 'path' => 'covers/missing.png', 'mime_type' => 'image/png', 'size' => 1,
            'content_evidence_json' => ['classification' => 'dealer_cover', 'permission' => 'owned', 'active' => true, 'collection' => 'dealer_cover_wallpapers'],
        ]);
        $svc = app(DealerMediaService::class);
        $options = $svc->coverOptions();
        $this->assertArrayHasKey('covers/a.png', $options);
        $this->assertArrayHasKey('covers/b.png', $options);
        $this->assertArrayNotHasKey('covers/inactive.png', $options);
        $this->assertArrayNotHasKey('covers/nolicense.png', $options);
        $this->assertArrayNotHasKey('covers/missing.png', $options);
        $this->assertContains($svc->chooseCover(), array_keys($options));
        app(SettingService::class)->set('dealer_onboarding.random_cover_enabled', false);
        $this->assertNull(app(DealerMediaService::class)->chooseCover());
        Storage::disk('public')->put('covers/default.png', $this->pngBytes());
        app(SettingService::class)->set('dealer_onboarding.default_cover', 'covers/default.png');
        $this->assertSame('covers/default.png', app(DealerMediaService::class)->chooseCover());
    }

    public function test_prepare_fills_missing_logo_and_cover_and_preserves_manual(): void
    {
        Storage::fake('public');
        $this->putCover('covers/wall.png');
        $filled = app(DealerMediaService::class)->prepare(['name' => 'Hòa Bình HVAC']);
        $this->assertNotEmpty($filled['logo']);
        Storage::disk('public')->assertExists($filled['logo']);
        $this->assertContains($filled['cover_image'], ['covers/wall.png']);
        app(SettingService::class)->set('dealer_onboarding.logo_default_mode', 'MANUAL_UPLOAD');
        Storage::disk('public')->put('branding/site.png', $this->pngBytes());
        app(SettingService::class)->set('dealer_onboarding.default_logo', 'branding/site.png');
        $manualMode = app(DealerMediaService::class)->prepare(['name' => 'Hòa Bình HVAC']);
        $this->assertNull($manualMode['logo']);
        $manual = app(DealerMediaService::class)->prepare([
            'name' => 'Hòa Bình HVAC',
            'logo' => 'covers/wall.png',
            'cover_image' => 'covers/wall.png',
        ]);
        $this->assertSame('covers/wall.png', $manual['logo']);
        $this->assertSame('covers/wall.png', $manual['cover_image']);
    }

    public function test_register_rejects_path_traversal_and_urls(): void
    {
        Storage::fake('public');
        $this->editor();
        $svc = app(DealerMediaService::class);
        foreach (['../secret.png', '/etc/passwd', 'https://evil.example/x.png', 'C:/windows/x.png'] as $bad) {
            try {
                $svc->registerExisting($bad, 'public', 'owned', 'internal', 'alt');
                $this->fail('Rejected path expected: '.$bad);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('path', $e->errors());
            }
        }
    }

    public function test_cover_library_requires_dealer_edit_or_create(): void
    {
        Storage::fake('public');
        $denied = User::factory()->create(['is_active' => true]);
        $this->actingAs($denied);
        $this->assertFalse(DealerCoverLibrary::canAccess());
        Permission::firstOrCreate(['name' => 'dealer.edit', 'guard_name' => 'web']);
        $editor = User::factory()->create(['is_active' => true]);
        $editor->givePermissionTo('dealer.edit');
        $this->actingAs($editor);
        $this->assertTrue(DealerCoverLibrary::canAccess());
        Storage::disk('public')->put('covers/reg.png', $this->pngBytes());
        Livewire::test(DealerCoverLibrary::class)
            ->set('path', 'covers/reg.png')
            ->set('disk', 'public')
            ->set('permission', 'owned')
            ->set('source', 'internal library')
            ->set('alt', 'Wallpaper')
            ->call('register')
            ->assertHasNoErrors();
        $this->assertSame(1, MediaFile::count());
        $this->assertSame('dealer_cover', MediaFile::first()->content_evidence_json['classification']);
    }

    public function test_onboarding_settings_describe_defaults_without_db_rows(): void
    {
        $described = app(DealerOnboardingSettings::class)->describe('logo_default_mode');
        $this->assertSame('INITIALS_LOGO', $described['effective']);
        $this->assertSame('default', $described['source']);
        $this->assertTrue(app(DealerOnboardingSettings::class)->get('random_cover_enabled'));
        $this->assertSame('dealer_cover_wallpapers', app(DealerOnboardingSettings::class)->get('cover_collection'));
        app(SettingService::class)->set('dealer_onboarding.logo_background', '#111111');
        $this->assertSame('#111111', app(DealerOnboardingSettings::class)->get('logo_background'));
        $this->assertSame('configured', app(DealerOnboardingSettings::class)->describe('logo_background')['source']);
    }

    public function test_store_uploads_on_fake_disk_without_r2(): void
    {
        Storage::fake('public');
        $this->editor();
        $file = UploadedFile::fake()->image('wall.jpg', 20, 20);
        $rows = app(DealerMediaService::class)->storeUploads([$file], 'licensed', 'studio', true, ['hero']);
        $this->assertCount(1, $rows);
        Storage::disk('public')->assertExists($rows[0]->path);
        $this->assertSame('licensed', $rows[0]->content_evidence_json['permission']);
        $this->assertContains('hero', $rows[0]->content_evidence_json['tags']);
    }

    public function test_register_does_not_overwrite_other_classification(): void
    {
        Storage::fake('public');
        $this->editor();
        Storage::disk('public')->put('studio/kept.png', $this->pngBytes());
        MediaFile::create([
            'disk' => 'public', 'path' => 'studio/kept.png', 'mime_type' => 'image/png', 'size' => 10,
            'content_evidence_json' => ['classification' => 'product_photo', 'permission' => 'owned'],
        ]);
        try {
            app(DealerMediaService::class)->registerExisting('studio/kept.png', 'public', 'owned', 'internal', 'alt');
            $this->fail('Other classification must be reserved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('path', $e->errors());
        }
        $this->assertSame('product_photo', MediaFile::where('path', 'studio/kept.png')->value('content_evidence_json')['classification']);
    }

    public function test_library_write_requires_auth_permission(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('covers/x.png', $this->pngBytes());
        $this->expectException(HttpException::class);
        app(DealerMediaService::class)->registerExisting('covers/x.png', 'public', 'owned', 'internal', 'alt');
    }

    public function test_super_admin_can_open_cover_library(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));
        $this->actingAs($user);
        $this->assertTrue(DealerCoverLibrary::canAccess());
    }
}
