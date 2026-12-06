<?php

namespace Tests\Feature;

use App\Filament\Pages\CatalogueDossierPage;
use App\Models\CatalogDossierModel;
use App\Models\CatalogDossierReview;
use App\Models\CatalogDossierSource;
use App\Models\CatalogDossierStatement;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CatalogueDossierReviewTest extends TestCase
{
    use RefreshDatabase;

    private function reviewer(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        return $user;
    }

    private function model(string $role = 'indoor'): CatalogDossierModel
    {
        $source = CatalogDossierSource::create([
            'sha256' => hash('sha256', 'review-fixture'),
            'brand' => 'Test', 'filename' => 'review.pdf', 'page_count' => 1,
        ]);

        return CatalogDossierModel::create([
            'catalog_dossier_source_id' => $source->id, 'model_key' => hash('sha256', 'model-'.$role),
            'model_raw' => 'MODEL-TEST', 'lookup_key' => 'modeltest', 'role' => $role,
        ]);
    }

    public function test_linking_an_unresolved_candidate_returns_form_error_and_preserves_data(): void
    {
        $model = $this->model('unresolved_mention');
        $product = Product::factory()->create();
        $before = $product->fresh()->getRawOriginal();
        Livewire::actingAs($this->reviewer())->test(CatalogueDossierPage::class)
            ->set('linkModelId', $model->id)->set('linkProductId', $product->id)
            ->set('reviewReason', 'Đối chiếu nội dung trang catalogue')
            ->call('linkProduct')
            ->assertHasErrors(['linkModelId'])
            ->assertSet('reviewReason', 'Đối chiếu nội dung trang catalogue')
            ->assertSee('Chọn model đã được xác định vai trò');
        $this->assertNull($model->fresh()->product_id);
        $this->assertSame('needs_review', $model->fresh()->review_state);
        $this->assertSame($before, $product->fresh()->getRawOriginal());
        $this->assertSame(0, CatalogDossierReview::count());
    }

    public function test_options_only_offer_models_with_resolved_roles_and_keep_candidates_in_review_list(): void
    {
        $candidate = $this->model('unresolved_mention');
        $resolved = CatalogDossierModel::create([
            'catalog_dossier_source_id' => $candidate->catalog_dossier_source_id,
            'model_key' => hash('sha256', 'resolved-model'), 'model_raw' => 'RESOLVED-MODEL',
            'lookup_key' => 'resolved', 'role' => 'outdoor',
        ]);
        $page = Livewire::actingAs($this->reviewer())->test(CatalogueDossierPage::class);
        $options = $page->instance()->dossierModelOptions();
        $this->assertArrayNotHasKey($candidate->id, $options);
        $this->assertArrayHasKey($resolved->id, $options);
        $page->assertSee('Ứng viên cần xác minh mã và vai trò');
    }

    public function test_valid_link_records_actor_and_reason_and_resets_previous_approval(): void
    {
        $model = $this->model();
        $product = Product::factory()->create();
        $statement = $this->statement($model);
        $statement->update(['review_state' => 'approved', 'review_reason' => 'Old review']);
        $model->update(['review_state' => 'approved']);
        $user = $this->reviewer();
        Livewire::actingAs($user)->test(CatalogueDossierPage::class)
            ->set('linkModelId', $model->id)->set('linkProductId', $product->id)
            ->set('reviewReason', 'Đã đối chiếu mã với trang nguồn')
            ->call('linkProduct')->assertHasNoErrors()->assertSet('reviewReason', '');
        $this->assertSame($product->id, $model->fresh()->product_id);
        $this->assertSame('needs_review', $model->fresh()->review_state);
        $this->assertSame('needs_review', $statement->fresh()->review_state);
        $this->assertNull($statement->fresh()->review_reason);
        $this->assertDatabaseHas('catalog_dossier_reviews', [
            'catalog_dossier_model_id' => $model->id, 'actor_id' => $user->id,
            'action' => 'link_product', 'reason' => 'Đã đối chiếu mã với trang nguồn',
        ]);
    }

    public function test_short_reason_and_deleted_product_return_specific_field_errors(): void
    {
        $model = $this->model();
        $product = Product::factory()->create();
        $product->delete();
        Livewire::actingAs($this->reviewer())->test(CatalogueDossierPage::class)
            ->set('linkModelId', $model->id)->set('linkProductId', $product->id)
            ->set('reviewReason', 'short')->call('linkProduct')
            ->assertHasErrors(['reviewReason', 'linkProductId']);
        $this->assertSame(0, CatalogDossierReview::count());
    }

    public function test_approval_without_link_or_pdf_returns_review_error_without_writing_audit(): void
    {
        $model = $this->model();
        $page = Livewire::actingAs($this->reviewer())->test(CatalogueDossierPage::class)
            ->set('reviewReason', 'Đối chiếu hồ sơ trước khi duyệt');
        $page->call('approveModel', $model->id)->assertHasErrors(['reviewReason']);
        $model->update(['product_id' => Product::factory()->create()->id]);
        $page->call('approveModel', $model->id)->assertHasErrors(['reviewReason'])
            ->assertSee('Nguồn PDF chưa có đường dẫn');
        $this->assertSame('needs_review', $model->fresh()->review_state);
        $this->assertSame(0, CatalogDossierReview::count());
    }

    public function test_candidate_and_mention_approval_are_field_errors_and_remain_unapproved(): void
    {
        $model = $this->model('unresolved_mention');
        $statement = $this->statement($model, 'mention');
        $page = Livewire::actingAs($this->reviewer())->test(CatalogueDossierPage::class)
            ->set('reviewReason', 'Đối chiếu ứng viên trước khi duyệt');
        $page->call('approveModel', $model->id)->assertHasErrors(['reviewReason']);
        $page->call('approveStatement', $statement->id)->assertHasErrors(['reviewReason']);
        $this->assertSame('needs_review', $statement->fresh()->review_state);
        $this->assertSame(0, CatalogDossierReview::count());
    }

    public function test_viewer_cannot_link_or_approve_by_calling_backend_methods(): void
    {
        $model = $this->model();
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->givePermissionTo('catalogue_dossier.view');
        Livewire::actingAs($viewer)->test(CatalogueDossierPage::class)
            ->call('linkProduct')->assertForbidden();
        Livewire::actingAs($viewer)->test(CatalogueDossierPage::class)
            ->call('approveModel', $model->id)->assertForbidden();
    }

    public function test_source_checksum_error_is_recoverable_and_approval_requires_matching_bytes(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('sources/review.pdf', 'wrong bytes');
        config(['catalogue.source_root' => $disk->path('sources')]);
        $model = $this->model();
        $model->update(['product_id' => Product::factory()->create()->id]);
        $model->source->update(['relative_path' => 'review.pdf', 'sha256' => hash('sha256', 'matching bytes')]);
        $statement = $this->statement($model);
        $user = $this->reviewer();
        $page = Livewire::actingAs($user)->test(CatalogueDossierPage::class)
            ->set('reviewReason', 'Đối chiếu đúng PDF đã đăng ký');
        $page->call('approveModel', $model->id)->assertHasErrors(['reviewReason'])
            ->assertSee('SHA-256 không khớp');
        $this->assertSame(0, CatalogDossierReview::count());
        $this->assertSame('needs_review', $model->fresh()->review_state);
        $disk->put('sources/review.pdf', 'matching bytes');
        $page->call('approveModel', $model->id)->assertHasNoErrors();
        $page->set('reviewReason', 'Đối chiếu thông số ở trang nguồn')
            ->call('approveStatement', $statement->id)->assertHasNoErrors();
        $this->assertSame('approved', $model->fresh()->review_state);
        $this->assertSame('approved', $statement->fresh()->review_state);
        $this->assertSame($user->id, $statement->fresh()->reviewed_by);
        $this->assertSame(2, CatalogDossierReview::count());
    }

    private function statement(CatalogDossierModel $model, string $kind = 'spec'): CatalogDossierStatement
    {
        return CatalogDossierStatement::create([
            'catalog_dossier_model_id' => $model->id, 'fingerprint' => hash('sha256', 'statement'),
            'kind' => $kind, 'field_key' => 'cooling_capacity', 'raw_value' => '5.20', 'pdf_page' => 1,
        ]);
    }
}
