<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportGovernancePage;
use App\Models\ImportGovernanceAudit;
use App\Models\User;
use App\Services\DataTransfer\ImportGovernanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ImportGovernanceTest extends TestCase
{
    public function test_missing_change_reason_is_a_field_error_and_writes_nothing(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($actor);
        $key = 'product_transfer.allow_update';
        $page = Livewire::test(ImportGovernancePage::class)
            ->set('modes.product_transfer__allow_update', 'ON')
            ->call('savePolicy', $key)
            ->assertHasErrors(['reasons.product_transfer__allow_update' => 'required']);
        $this->assertSame('OFF', app(ImportGovernanceService::class)->mode($key));
        $this->assertDatabaseCount('import_governance_audits', 0);
        $page->set('reasons.product_transfer__allow_update', " \t ")
            ->call('savePolicy', $key)
            ->assertHasErrors(['reasons.product_transfer__allow_update' => 'required'])
            ->assertSee('Vui lòng nhập lý do thay đổi chính sách trước khi lưu.');
        $page->set('reasons.product_transfer__allow_update', '  Đổi có kiểm soát  ')
            ->call('savePolicy', $key)->assertHasNoErrors()
            ->assertSet('reasons.product_transfer__allow_update', '');
        $this->assertSame('ON', app(ImportGovernanceService::class)->mode($key));
        $this->assertDatabaseCount('import_governance_audits', 1);
        $this->assertDatabaseHas('import_governance_audits', ['policy_key' => $key, 'reason' => 'Đổi có kiểm soát', 'changed_by' => $actor->id]);
    }

    public function test_invalid_mode_does_not_write_policy_or_audit(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($actor);
        Livewire::test(ImportGovernancePage::class)
            ->set('modes.product_transfer__allow_update', 'INVALID')
            ->set('reasons.product_transfer__allow_update', 'Valid reason')
            ->call('savePolicy', 'product_transfer.allow_update')
            ->assertHasErrors(['modes.product_transfer__allow_update' => 'in']);
        $this->assertDatabaseCount('import_governance_audits', 0);
        $this->assertSame('OFF', app(ImportGovernanceService::class)->mode('product_transfer.allow_update'));
    }

    public function test_view_only_actor_cannot_save_even_when_reason_is_missing(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->givePermissionTo(Permission::findOrCreate('import_governance.view', 'web'));
        $this->actingAs($actor);
        Livewire::test(ImportGovernancePage::class)->call('savePolicy', 'product_transfer.allow_update')->assertForbidden();
        $this->assertDatabaseCount('import_governance_audits', 0);
    }

    public function test_forged_locked_policy_change_remains_forbidden(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($actor);
        Livewire::test(ImportGovernancePage::class)
            ->set('modes.integrity__manifest', 'OFF')
            ->set('reasons.integrity__manifest', 'Cannot bypass integrity')
            ->call('savePolicy', 'integrity.manifest')->assertForbidden();
        $this->assertDatabaseCount('import_governance_audits', 0);
        $this->assertSame('ENFORCE', app(ImportGovernanceService::class)->mode('integrity.manifest'));
    }

    use RefreshDatabase;

    public function test_business_policy_change_requires_reason_and_writes_append_only_audit(): void
    {
        $role = Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        $actor = User::factory()->create();
        $actor->assignRole($role);
        $service = app(ImportGovernanceService::class);
        $service->change('product_transfer.allow_update', 'ON', 'Controlled transfer test', $actor);
        $this->assertTrue($service->enabled('product_transfer.allow_update'));
        $this->assertDatabaseHas('import_governance_audits', ['policy_key' => 'product_transfer.allow_update', 'old_mode' => 'OFF', 'new_mode' => 'ON', 'changed_by' => $actor->id]);
        $this->assertSame('Controlled transfer test', ImportGovernanceAudit::firstOrFail()->reason);
    }

    public function test_system_integrity_policy_cannot_be_disabled(): void
    {
        $role = Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        $actor = User::factory()->create();
        $actor->assignRole($role);
        $this->expectException(InvalidArgumentException::class);
        app(ImportGovernanceService::class)->change('integrity.manifest', 'OFF', 'must fail', $actor);
    }

    public function test_admin_page_manages_business_policy_and_displays_locked_rules_and_audit(): void
    {
        $role = Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        $actor = User::factory()->create();
        $actor->assignRole($role);
        $this->actingAs($actor);

        Livewire::test(ImportGovernancePage::class)
            ->assertOk()
            ->assertSee('product_transfer.detach_catalog_lineage')
            ->assertSee('LOCKED')
            ->assertSee('Chưa áp dụng')
            ->set('modes', ['product_transfer__allow_update' => 'ON'])
            ->set('reasons', ['product_transfer__allow_update' => 'Browser governance certification'])
            ->call('savePolicy', 'product_transfer.allow_update')
            ->assertHasNoErrors()
            ->assertSee('Browser governance certification');

        $this->assertDatabaseHas('import_governance_audits', [
            'policy_key' => 'product_transfer.allow_update',
            'new_mode' => 'ON',
            'changed_by' => $actor->id,
        ]);
    }

    public function test_inactive_policy_cannot_be_changed_or_presented_as_effective(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $actor->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($actor);

        Livewire::test(ImportGovernancePage::class)
            ->assertSee('Chưa áp dụng')
            ->call('savePolicy', ImportGovernanceService::DETACH_CATALOG_LINEAGE)
            ->assertStatus(422);
        $this->assertDatabaseCount('import_governance_audits', 0);
    }

    public function test_required_permission_inventory_is_configured(): void
    {
        foreach ([
            'import_governance.view', 'import_governance.change', 'product_transfer.run',
            'product_transfer.detach_catalog_lineage', 'product_import.run', 'catalog_import.run',
            'system_restore.run', 'bulk_import.run', 'bulk_update.run', 'bulk_retry.run',
        ] as $permission) {
            [$module, $action] = explode('.', $permission, 2);
            $this->assertArrayHasKey($module, config('permissions'));
            $this->assertArrayHasKey($action, config("permissions.{$module}.permissions"));
        }
    }
}
