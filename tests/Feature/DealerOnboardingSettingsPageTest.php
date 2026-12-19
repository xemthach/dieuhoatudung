<?php

namespace Tests\Feature;

use App\Filament\Pages\DealerOnboardingSettingsPage;
use App\Models\User;
use App\Services\Dealer\DealerOnboardingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DealerOnboardingSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $permissions): User
    {
        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }

    public function test_view_access_without_edit_cannot_save(): void
    {
        $this->user(['settings.view']);
        $this->assertTrue(DealerOnboardingSettingsPage::canAccess());
        Livewire::test(DealerOnboardingSettingsPage::class)
            ->set('form.random_cover_enabled', false)
            ->call('save')
            ->assertForbidden();
        $this->assertTrue(app(DealerOnboardingSettings::class)->get('random_cover_enabled'));
    }

    public function test_boolean_roundtrip_and_mandatory_review_contract(): void
    {
        $this->user(['settings.view', 'settings.edit']);
        $payload = app(DealerOnboardingSettings::class)->all();
        $payload['random_cover_enabled'] = false;
        $payload['ai_generate_seo_enabled'] = false;
        $payload['ai_draft_review_required'] = false;
        $payload['logo_palette'] = ['#0F766E', '#111111'];
        Livewire::test(DealerOnboardingSettingsPage::class)
            ->set('form', array_merge($payload, [
                'random_cover_enabled' => false,
                'ai_generate_seo_enabled' => false,
                'ai_draft_review_required' => false,
            ]))
            ->set('paletteText', "#0F766E\n#111111")
            ->call('save')
            ->assertHasNoErrors();
        $settings = app(DealerOnboardingSettings::class);
        $this->assertFalse($settings->get('random_cover_enabled'));
        $this->assertFalse($settings->get('ai_generate_seo_enabled'));
        $review = $settings->describe('ai_draft_review_required');
        $this->assertFalse($review['configured']);
        $this->assertTrue($review['effective']);
        $this->assertSame('mandatory_contract', $review['source']);
        $this->assertSame(['#0F766E', '#111111'], $settings->get('logo_palette'));
    }

    public function test_unauthorized_user_cannot_access_page(): void
    {
        $this->user([]);
        $this->assertFalse(DealerOnboardingSettingsPage::canAccess());
    }
}
