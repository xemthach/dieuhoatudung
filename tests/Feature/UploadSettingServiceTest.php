<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Services\Settings\SettingService;
use App\Services\Settings\UploadSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UploadSettingServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_key_uses_each_callers_default_without_poisoning_cache(): void
    {
        $settings = app(SettingService::class);
        $this->assertSame('first', $settings->get('missing.unconfigured', 'first'));
        $this->assertSame('second', $settings->get('missing.unconfigured', 'second'));
        $settings->set('missing.unconfigured', 'saved');
        $this->assertSame('saved', $settings->get('missing.unconfigured', 'fallback'));
    }

    public function test_direct_model_updates_renames_and_deletes_invalidate_settings_cache(): void
    {
        $settings = app(SettingService::class);
        $item = SiteSetting::create(['group' => 'sample', 'key' => 'value', 'value' => 'old', 'type' => 'text']);
        $this->assertSame('old', $settings->get('sample.value'));
        $item->update(['value' => 'new']);
        $this->assertSame('new', $settings->get('sample.value'));
        $item->update(['key' => 'renamed']);
        $this->assertSame('missing', $settings->get('sample.value', 'missing'));
        $this->assertSame('new', $settings->get('sample.renamed'));
        $item->delete();
        $this->assertSame('missing', $settings->get('sample.renamed', 'missing'));
    }

    public function test_false_zero_and_empty_are_not_replaced_by_caller_default(): void
    {
        $settings = app(SettingService::class);
        $settings->set('example.flag', false);
        $settings->set('example.zero', 0, type: 'integer');
        $settings->set('example.text', '');
        $this->assertFalse($settings->get('example.flag', true));
        $this->assertSame(0, $settings->get('example.zero', 9));
        $this->assertSame('', $settings->get('example.text', 'fallback'));
    }

    public function test_rolled_back_transaction_does_not_leave_uncommitted_value_in_cache(): void
    {
        $settings = app(SettingService::class);
        $settings->set('example.rollback', 'before');
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($settings): void {
                $settings->set('example.rollback', 'uncommitted');
                $this->assertSame('uncommitted', $settings->get('example.rollback'));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException $error) {
            $this->assertSame('rollback', $error->getMessage());
        }
        $this->assertSame('before', $settings->get('example.rollback'));
    }

    public function test_brand_logo_limit_uses_its_own_setting(): void
    {
        app(SettingService::class)->set('upload.brand_logo_max_size_kb', '8192');
        $schema = \App\Filament\Resources\Brands\Schemas\BrandForm::configure(\Filament\Schemas\Schema::make(new \App\Filament\Resources\Brands\Pages\CreateBrand()));
        $this->assertSame(8192, $schema->getComponent('logo', withHidden: true)->getMaxSize());
    }

    public function test_hero_image_form_follows_saved_setting_and_rejects_disallowed_mime(): void
    {
        $settings = app(SettingService::class);
        $settings->set('upload.image_max_size_kb', '20480');
        $settings->set('upload.allowed_image_types', 'image/png');
        $schema = \App\Filament\Resources\HeroSlides\Schemas\HeroSlideForm::configure(\Filament\Schemas\Schema::make(new \App\Filament\Resources\HeroSlides\Pages\CreateHeroSlide()));
        $component = $schema->getComponent('background_image', withHidden: true);
        $this->assertNotNull($component);
        $this->assertSame(20480, $component->getMaxSize());
        $this->assertSame(['image/png'], $component->getAcceptedFileTypes());
        $settings->set('upload.image_max_size_kb', '5120');
        $this->assertSame(5120, $component->getMaxSize());
    }

    public function test_hero_slide_accepts_six_mb_only_when_allowed_by_setting(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $user = \App\Models\User::factory()->create(['is_active' => true]);
        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $settings = app(SettingService::class);
        $settings->set('upload.allowed_image_types', 'image/png');
        $settings->set('upload.image_max_size_kb', '5120');
        $file = \Illuminate\Http\UploadedFile::fake()->image('hero.png')->size(6451);
        \Livewire\Livewire::test(\App\Filament\Resources\HeroSlides\Pages\CreateHeroSlide::class)
            ->fillForm(['background_type' => 'image', 'background_image' => $file])
            ->call('create')->assertHasFormErrors(['background_image']);
        $this->assertSame(0, \App\Models\HeroSlide::count());
        $settings->set('upload.image_max_size_kb', '20480');
        \Livewire\Livewire::test(\App\Filament\Resources\HeroSlides\Pages\CreateHeroSlide::class)
            ->fillForm(['background_type' => 'image', 'background_image' => $file])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, \App\Models\HeroSlide::count());
    }

    public function test_blank_upload_settings_fall_back_to_safe_defaults(): void
    {
        SiteSetting::create(['group' => 'upload', 'key' => 'document_max_size_kb', 'value' => '', 'type' => 'text']);
        SiteSetting::create(['group' => 'upload', 'key' => 'file_max_size_kb', 'value' => '', 'type' => 'text']);
        SiteSetting::create(['group' => 'upload', 'key' => 'allowed_file_types', 'value' => '', 'type' => 'text']);

        app(SettingService::class)->clearAllCache();

        $uploads = app(UploadSettingService::class);

        $this->assertSame(51200, $uploads->documentMaxSizeKb());
        $this->assertSame(51200, $uploads->fileMaxSizeKb());
        $this->assertContains('application/pdf', $uploads->allowedFileTypes());
        $this->assertSame(51200, $uploads->temporaryFileUploadMaxSizeKb());
    }

    public function test_livewire_temporary_upload_limit_uses_application_upload_limit(): void
    {
        $this->assertContains('max:51200', config('livewire.temporary_file_upload.rules'));
    }

    public function test_campaign_image_limit_uses_general_image_limit(): void
    {
        SiteSetting::updateOrCreate(
            ['group' => 'upload', 'key' => 'image_max_size_kb'],
            ['value' => '20480', 'type' => 'text']
        );

        app(SettingService::class)->clearAllCache();

        $uploads = app(UploadSettingService::class);

        $this->assertSame(20480, $uploads->campaignImageMaxSizeKb());
    }

    public function test_allowed_image_extensions_are_derived_from_mime_settings(): void
    {
        SiteSetting::updateOrCreate(
            ['group' => 'upload', 'key' => 'allowed_image_types'],
            ['value' => 'image/jpeg,image/webp', 'type' => 'text']
        );

        app(SettingService::class)->clearAllCache();

        $this->assertSame(['jpg', 'jpeg', 'webp'], app(UploadSettingService::class)->allowedImageExtensions());
    }
}
