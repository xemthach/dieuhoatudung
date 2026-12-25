<?php

namespace Tests\Feature;

use App\Filament\Resources\Dealers\Pages\CreateDealer;
use App\Filament\Resources\Dealers\Pages\EditDealer;
use App\Models\AdministrativeUnit;
use App\Models\Dealer;
use App\Models\User;
use App\Services\DataTransfer\Modules\DealerImportHandler;
use App\Services\Dealer\DealerCodeGenerator;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Dealer\DealerSlugService;
use App\Services\Settings\SettingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DealerIdentityAutomationTest extends TestCase
{
    use RefreshDatabase;

    private function address(): array
    {
        $province = AdministrativeUnit::firstOrCreate(['scheme' => 'current', 'kind' => 'province', 'code' => '01'], [
            'dataset_version' => config('dealers.current_version'), 'name' => 'Hà Nội', 'full_name' => 'Hà Nội', 'slug' => 'ha-noi',
        ]);
        $ward = AdministrativeUnit::firstOrCreate(['scheme' => 'current', 'kind' => 'ward', 'code' => '00001'], [
            'dataset_version' => config('dealers.current_version'), 'name' => 'Ba Đình', 'full_name' => 'Ba Đình', 'slug' => 'ba-dinh', 'parent_id' => $province->id,
        ]);

        return ['province_id' => $province->id, 'ward_id' => $ward->id, 'address_line' => '1 Đường thử nghiệm'];
    }

    private function editor(array $extra = []): User
    {
        $permissions = ['dealer.view', 'dealer.create', 'dealer.edit', ...$extra];
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }

    public function test_form_preview_code_is_retained_and_create_is_never_public(): void
    {
        Storage::fake('public');
        $this->editor();
        $page = Livewire::test(CreateDealer::class);
        $code = $page->get('data.code');
        $this->assertMatchesRegularExpression('/^DL-[A-HJ-NP-Z2-9]{6}$/', $code);
        $this->assertNotEmpty($page->get('data._code_signature'));
        $page->fillForm(['name' => 'Đại lý Hòa Bình', ...$this->address(), 'is_active' => true])
            ->call('create')->assertHasNoFormErrors();
        $dealer = Dealer::sole();
        $this->assertSame($code, $dealer->code);
        $this->assertFalse($dealer->is_active);
        $this->assertNotEmpty($dealer->logo);
        Storage::disk('public')->assertExists($dealer->logo);
        $this->get(route('dealers.show', $dealer->slug))->assertNotFound();
    }

    public function test_edit_name_preserves_identity_and_manual_media(): void
    {
        Storage::fake('public');
        $this->editor();
        $dealer = Dealer::create(['name' => 'Tên gốc', 'code' => 'KEPT-001', 'slug' => 'url-thu-cong', 'logo' => 'manual/logo.png', 'cover_image' => 'manual/cover.png', ...$this->address()]);
        Livewire::test(EditDealer::class, ['record' => $dealer->id])
            ->fillForm(['name' => 'Tên mới'])->call('save')->assertHasNoFormErrors();
        $dealer->refresh();
        $this->assertSame('KEPT-001', $dealer->code);
        $this->assertSame('url-thu-cong', $dealer->slug);
        $this->assertSame('manual/logo.png', $dealer->logo);
        $this->assertSame('manual/cover.png', $dealer->cover_image);
    }

    public function test_code_generator_avoids_soft_deleted_codes_and_honors_configuration(): void
    {
        $old = Dealer::create(['name' => 'Old', 'code' => 'FIXED-AAAAAA', ...$this->address()]);
        $old->delete();
        $generator = new class(app(DealerOnboardingSettings::class)) extends DealerCodeGenerator
        {
            private int $calls = 0;

            protected function candidate(): string
            {
                return ++$this->calls === 1 ? 'FIXED-AAAAAA' : 'FIXED-BBBBBB';
            }
        };
        $this->assertSame('FIXED-BBBBBB', $generator->generate());
        app(SettingService::class)->set('dealer_onboarding.code_prefix', 'TEST');
        app(SettingService::class)->set('dealer_onboarding.code_length', 10);
        $this->assertMatchesRegularExpression('/^TEST-[A-HJ-NP-Z2-9]{10}$/', app(DealerCodeGenerator::class)->generate());
    }

    public function test_generated_preview_retries_real_unique_constraint_but_manual_code_does_not(): void
    {
        Dealer::create(['name' => 'Existing', 'code' => 'DUPLICATE', ...$this->address()]);
        $next = (new Dealer(['name' => 'Generated preview', 'code' => 'DUPLICATE', ...$this->address()]))->withGeneratedCode();
        $next->save();
        $this->assertNotSame('DUPLICATE', $next->code);
        $this->assertSame(2, Dealer::count());
        $this->expectException(UniqueConstraintViolationException::class);
        Dealer::create(['name' => 'Manual duplicate', 'code' => 'DUPLICATE', ...$this->address()]);
    }

    public function test_auto_slug_suffixes_but_manual_duplicate_is_rejected(): void
    {
        $first = Dealer::create(['name' => 'Điện Lạnh Hòa Bình', ...$this->address()]);
        $second = Dealer::create(['name' => 'Điện Lạnh Hòa Bình', ...$this->address()]);
        $this->assertSame('dien-lanh-hoa-binh', $first->slug);
        $this->assertSame('dien-lanh-hoa-binh-2', $second->slug);
        $this->expectException(ValidationException::class);
        Dealer::create(['name' => 'Other', 'slug' => $first->slug, ...$this->address()]);
    }

    public function test_manual_code_change_needs_policy_and_permission(): void
    {
        $this->editor();
        $dealer = Dealer::create(['name' => 'Stable', 'code' => 'ORIGINAL', ...$this->address()]);
        try {
            app(DealerSlugService::class)->save($dealer, ['code' => 'CHANGED']);
            $this->fail('Policy must reject code override');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('code', $error->errors());
        }
        $this->assertSame('ORIGINAL', $dealer->fresh()->code);
        app(SettingService::class)->set('dealer_onboarding.manual_code_override', true);
        try {
            app(DealerSlugService::class)->save($dealer, ['code' => 'CHANGED']);
            $this->fail('Permission must reject code override');
        } catch (AuthorizationException $error) {
            $this->assertSame('ORIGINAL', $dealer->fresh()->code);
        }
        $this->editor(['dealer.override_code']);
        app(DealerSlugService::class)->save($dealer, ['code' => 'CHANGED']);
        $this->assertSame('CHANGED', $dealer->fresh()->code);
    }

    public function test_missing_import_code_requires_stable_slug_and_is_idempotent(): void
    {
        $this->address();
        $handler = app(DealerImportHandler::class);
        $row = ['name' => 'Import có định danh', 'slug' => 'import-co-dinh-danh', 'address_line' => '1 Đường thử nghiệm', 'province_code' => '01', 'ward_code' => '00001'];
        $this->assertNotEmpty($handler->validateRow($row, 'upsert', 'code'));
        $this->assertSame([], $handler->validateRow($row, 'upsert', 'slug'));
        $this->assertSame('created', $handler->importRow($row, 'upsert', 'slug'));
        $code = Dealer::sole()->code;
        $this->assertSame('skipped', $handler->importRow($row, 'upsert', 'slug'));
        $this->assertSame(1, Dealer::count());
        $this->assertSame($code, Dealer::sole()->code);
        $this->assertNotEmpty($handler->validateRow($row + ['code' => 'REIDENTIFIED'], 'upsert', 'slug'));
        $row['slug'] = 'Import Không Chuẩn';
        $this->assertNotEmpty($handler->validateRow($row, 'upsert', 'slug'));
    }

    public function test_failed_create_cleans_new_initials_logo_and_retry_does_not_duplicate(): void
    {
        Storage::fake('public');
        $this->editor(['dealer.override_code']);
        app(SettingService::class)->set('dealer_onboarding.manual_code_override', true);
        Dealer::create(['name' => 'Existing dealer', 'code' => 'DUPLICATE', ...$this->address()]);

        $page = Livewire::test(CreateDealer::class);
        $page->set('data._logo_mode', 'INITIALS_LOGO');
        $data = [
            'name' => 'Điện Lạnh Ánh Dương',
            'code' => 'DUPLICATE',
            'slug' => 'dien-lanh-anh-duong-retry',
            ...$this->address(),
        ];
        $creation = new \ReflectionMethod(CreateDealer::class, 'handleRecordCreation');
        $creation->setAccessible(true);

        $filesBefore = Storage::disk('public')->files('dealer-onboarding/initials');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $creation->invoke($page->instance(), $data);
                $this->fail('The duplicate manual code must preserve the database exception.');
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // The original persistence error is intentionally rethrown.
            }

            $this->assertSame(1, Dealer::count());
            $this->assertSame('Existing dealer', Dealer::sole()->name);
            $filesAfter = Storage::disk('public')->files('dealer-onboarding/initials');
            $this->assertSame([], array_values(array_diff($filesAfter, $filesBefore)));
            $this->assertSame([], array_values(array_diff($filesBefore, $filesAfter)));
        }
    }

    public function test_stale_signed_preview_code_is_retried_at_save_not_blocked_by_form_validation(): void
    {
        Storage::fake('public');
        $this->editor();
        $page = Livewire::test(CreateDealer::class);
        $code = $page->get('data.code');
        Dealer::create(['name' => 'Concurrent winner', 'code' => $code, ...$this->address()]);
        $page->fillForm(['name' => 'Concurrent second', ...$this->address()])->call('create')->assertHasNoFormErrors();
        $this->assertSame(2, Dealer::count());
        $this->assertNotSame($code, Dealer::where('name', 'Concurrent second')->sole()->code);
    }

    public function test_tampered_media_path_is_not_persisted(): void
    {
        Storage::fake('public');
        $this->editor();
        $page = Livewire::test(CreateDealer::class)->fillForm(['name' => 'Tampered media', ...$this->address()]);
        $page->set('data.logo', ['someone-elses/private-file.png'])->call('create');
        $this->assertNotSame('someone-elses/private-file.png', Dealer::first()?->logo);
    }

    public function test_settings_disable_auto_identity_and_manual_logo_mode_is_respected(): void
    {
        Storage::fake('public');
        $this->editor();
        app(SettingService::class)->set('dealer_onboarding.logo_default_mode', 'INITIALS_LOGO');
        Livewire::test(CreateDealer::class)->fillForm(['name' => 'Không logo', ...$this->address()])
            ->set('data._logo_mode', 'MANUAL_UPLOAD')->call('create')->assertHasNoFormErrors();
        $this->assertNull(Dealer::sole()->logo);
        app(SettingService::class)->set('dealer_onboarding.auto_generate_code', false);
        $this->expectException(ValidationException::class);
        Dealer::create(['name' => 'Missing code', ...$this->address()]);
    }
}
