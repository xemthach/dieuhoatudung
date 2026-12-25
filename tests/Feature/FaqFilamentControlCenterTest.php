<?php

namespace Tests\Feature;

use App\Filament\Pages\FaqControlCenter;
use App\Filament\Resources\Faqs\FaqResource;
use App\Filament\Resources\Faqs\Pages\CreateFaq;
use App\Filament\Resources\Faqs\Pages\EditFaq;
use App\Filament\Resources\Faqs\Pages\ListFaqs;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Filament\Resources\Shared\RelationManagers\FaqsRelationManager;
use App\Models\Faq;
use App\Models\FaqTopic;
use App\Models\Post;
use App\Models\Product;
use App\Services\Faq\FaqPublicationService;
use App\Services\Faq\FaqSchema;
use App\Services\Faq\FaqSettings;
use App\Services\Settings\SettingService;
use Database\Factories\UserFactory;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FaqFilamentControlCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_form_schema_does_not_expose_status_select_and_table_omits_force_delete(): void
    {
        $form = file_get_contents(app_path('Filament/Resources/Faqs/Schemas/FaqForm.php'));
        $this->assertStringNotContainsString("Select::make('status')", $form);
        $this->assertStringContainsString("Toggle::make('evidence.verified')", $form);
        $this->assertStringContainsString("Toggle::make('is_global')", $form);
        $this->assertStringContainsString("Toggle::make('is_featured')", $form);
        $this->assertStringContainsString('editorial_priority', $form);
        $this->assertStringContainsString('source_type', $form);

        $source = file_get_contents(app_path('Filament/Resources/Faqs/Tables/FaqsTable.php'));
        $this->assertStringNotContainsString('ForceDelete', $source);
        $edit = file_get_contents(app_path('Filament/Resources/Faqs/Pages/EditFaq.php'));
        $this->assertStringNotContainsString('ForceDeleteAction', $edit);
        $this->assertStringContainsString('faq.publish', $edit);
    }

    public function test_create_forces_draft_and_publish_action_requires_permission_and_evidence(): void
    {
        $editor = $this->actor(['faq.view', 'faq.create', 'faq.edit']);
        Livewire::actingAs($editor)
            ->test(CreateFaq::class)
            ->fillForm([
                'question' => 'Inverter là gì?',
                'answer' => 'Máy điều chỉnh công suất.',
                'source_type' => 'editorial',
                'is_global' => true,
                'is_featured' => false,
                'editorial_priority' => 3,
                'sort_order' => 0,
                'evidence' => [
                    'verified' => true,
                    'sources' => [['label' => 'docs', 'url' => 'https://example.test/a']],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $faq = Faq::query()->first();
        $this->assertSame('draft', $faq->status);
        $this->assertTrue((bool) $faq->is_global);

        Livewire::actingAs($editor)
            ->test(EditFaq::class, ['record' => $faq->getRouteKey()])
            ->assertActionHidden('publish');

        $publisher = $this->actor(['faq.view', 'faq.edit', 'faq.publish']);
        Livewire::actingAs($publisher)
            ->test(EditFaq::class, ['record' => $faq->getRouteKey()])
            ->fillForm([
                'question' => 'Inverter là gì?',
                'answer' => 'Máy điều chỉnh công suất.',
                'evidence' => [
                    'verified' => false,
                    'sources' => [],
                ],
            ])
            ->call('save')
            ->callAction('publish');

        $this->assertNotSame('published', $faq->fresh()->status);

        Livewire::actingAs($publisher)
            ->test(EditFaq::class, ['record' => $faq->getRouteKey()])
            ->fillForm([
                'question' => 'Inverter là gì?',
                'answer' => 'Máy điều chỉnh công suất.',
                'evidence' => [
                    'verified' => true,
                    'sources' => [['label' => 'docs', 'url' => 'https://example.test/a']],
                ],
            ])
            ->call('save')
            ->callAction('publish');

        $published = $faq->fresh();
        $this->assertSame('published', $published->status);
        $this->assertNotNull($published->reviewed_by);
    }

    public function test_control_center_is_gated_and_settings_persist_supported_keys_only(): void
    {
        $viewer = $this->actor(['faq.view']);
        Livewire::actingAs($viewer)
            ->test(FaqControlCenter::class)
            ->assertOk()
            ->call('setSection', 'settings')
            ->assertOk();
        try {
            Livewire::actingAs($viewer)->test(FaqControlCenter::class)->call('saveSettings');
        } catch (\Throwable) {
            // Livewire may surface abort as HTTP or snapshot exception.
        }
        $this->assertSame([], app(SettingService::class)->get('faq.global', []));

        $admin = $this->actor(['faq.view', 'faq.edit', 'settings.view', 'settings.edit']);
        Livewire::actingAs($admin)
            ->test(FaqControlCenter::class)
            ->set('settingsModule', 'global')
            ->set('settingsForm.enabled', true)
            ->set('settingsForm.page_size', 8)
            ->set('settingsForm.search_driver', 'meilisearch')
            ->call('saveSettings')
            ->assertOk();

        $stored = app(SettingService::class)->get('faq.global', []);
        $this->assertTrue((bool) $stored['enabled']);
        $this->assertSame(8, (int) $stored['page_size']);
        $this->assertSame('database', $stored['search_driver']);
        $this->assertFalse($stored['ai_generation']);
        $explain = app(FaqSettings::class)->explain('global');
        $this->assertArrayHasKey('configured', $explain['search_driver']);
        $this->assertArrayHasKey('effective', $explain['search_driver']);
        $this->assertArrayHasKey('source', $explain['search_driver']);
    }

    public function test_settings_module_rejects_arbitrary_scope(): void
    {
        $admin = $this->actor(['faq.view', 'settings.edit']);
        Livewire::actingAs($admin)->test(FaqControlCenter::class)
            ->set('settingsModule', '../arbitrary')
            ->call('saveSettings')
            ->assertHasErrors(['settingsModule']);
        $this->assertSame([], app(SettingService::class)->get('faq.../arbitrary', []));
    }

    public function test_relation_manager_attach_does_not_rewrite_faq_content(): void
    {
        $this->actor(['faq.view', 'faq.edit', 'post.view', 'post.edit']);
        $faq = Faq::factory()->create([
            'question' => 'Keep question?',
            'answer' => 'Keep answer.',
            'group' => 'blog',
        ]);
        $post = Post::factory()->create();
        $post->faqs()->attach($faq->id, ['sort_order' => 4]);

        $this->assertTrue(FaqsRelationManager::canViewForRecord($post, EditPost::class));

        $post->faqs()->updateExistingPivot($faq->id, ['sort_order' => 9]);
        $this->assertSame('Keep question?', $faq->fresh()->question);
        $this->assertSame(9, (int) $post->faqs()->first()->pivot->sort_order);
    }

    public function test_list_remains_read_only_when_topic_tables_are_missing(): void
    {
        $editor = $this->actor(['faq.view', 'faq.create', 'faq.edit']);
        $faq = Faq::factory()->create(['question' => 'FAQ legacy vẫn xem được']);
        Schema::drop('faq_topic');
        Schema::drop('faq_topics');
        $this->app->forgetScopedInstances();

        $this->assertFalse(app(FaqSchema::class)->ready());
        Livewire::actingAs($editor)->test(ListFaqs::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$faq])
            ->assertSee('chế độ chỉ đọc');
        $this->assertFalse(FaqResource::canCreate());
        $this->assertFalse(FaqResource::canEdit($faq));
        $this->get('/admin/faqs/create')->assertForbidden();
        $this->get('/admin/faqs/'.$faq->id.'/edit')->assertForbidden();
        $this->get('/faq')->assertOk();
    }

    public function test_duplicate_activate_bulk_topics_and_preview_are_livewire_gated(): void
    {
        $product = Product::factory()->create(['is_active' => true]);
        $topic = FaqTopic::query()->create(['name' => 'Inverter', 'slug' => 'inverter']);
        $faq = Faq::factory()->create([
            'question' => 'Có nhân bản được không?',
            'answer' => 'Có, thành draft.',
            'is_active' => false,
            'source_type' => 'ai',
            'provenance' => ['job_id' => 9],
        ]);
        $faq->topics()->attach($topic->id);
        $product->faqs()->attach($faq->id, ['sort_order' => 2]);

        $viewer = $this->actor(['faq.view']);
        Livewire::actingAs($viewer)->test(ListFaqs::class)
            ->assertTableActionHidden('duplicate', $faq)
            ->assertTableActionHidden('activate', $faq)
            ->assertTableBulkActionHidden('activate')
            ->assertTableBulkActionHidden('assign_topics')
            ->assertTableActionHidden('public_preview', $faq);

        $editor = $this->actor(['faq.view', 'faq.create', 'faq.edit']);
        Livewire::actingAs($editor)->test(ListFaqs::class)
            ->assertCanSeeTableRecords([$faq])
            ->assertSee('Có, thành draft.')
            ->assertSee('1 SP')
            ->callTableAction('duplicate', $faq)
            ->callTableAction('activate', $faq)
            ->callTableBulkAction('assign_topics', [$faq], ['topic_ids' => [$topic->id]]);

        $this->assertSame('draft', $faq->fresh()->status);
        $this->assertTrue((bool) $faq->fresh()->is_active);
        $this->assertNotSame('published', $faq->fresh()->status);

        $copy = Faq::query()->where('id', '!=', $faq->id)->first();
        $this->assertNotNull($copy);
        $this->assertSame('draft', $copy->status);
        $this->assertFalse((bool) $copy->is_active);
        $this->assertNull($copy->reviewed_by);
        $this->assertSame([$topic->id], $copy->topics()->pluck('faq_topics.id')->all());
        $this->assertSame([$product->id], $copy->products()->pluck('products.id')->all());
        $this->assertSame(2, Faq::query()->count());
        $this->assertSame(2, (int) $product->faqs()->count());

        Livewire::actingAs($editor)->test(EditFaq::class, ['record' => $faq->getRouteKey()])
            ->assertActionVisible('ai_review')
            ->assertActionHidden('public_preview')
            ->callAction('deactivate');
        $this->assertFalse((bool) $faq->fresh()->is_active);
        $this->assertSame('draft', $faq->fresh()->status);

        $other = Faq::factory()->create(['question' => 'Bulk off?', 'answer' => 'Yes', 'is_active' => true]);
        Livewire::actingAs($editor)->test(ListFaqs::class)
            ->callTableBulkAction('deactivate', [$other]);
        $this->assertFalse((bool) $other->fresh()->is_active);
        $this->assertSame('draft', $other->fresh()->status);

        $publisher = $this->actor(['faq.view', 'faq.edit', 'faq.publish']);
        $faq->forceFill([
            'evidence' => ['verified' => true, 'sources' => [['label' => 'docs', 'url' => 'https://example.test/a']]],
        ])->save();
        app(FaqPublicationService::class)->publish($faq->fresh(), $publisher);
        $this->assertSame('published', $faq->fresh()->status);

        $published = $faq->fresh();
        $previewUrl = route('faq.dieu-hoa', ['q' => $published->question]);
        Livewire::actingAs($editor)->test(ListFaqs::class)
            ->assertTableActionVisible('public_preview', $published)
            ->assertTableActionHasUrl('public_preview', $previewUrl, $published);

        $draft = Faq::factory()->create(['question' => 'Chưa xuất bản', 'answer' => 'Ẩn link']);
        Livewire::actingAs($editor)->test(ListFaqs::class)
            ->assertTableActionHidden('public_preview', $draft);
    }

    public function test_list_page_is_permission_gated(): void
    {
        $user = $this->actor(['dashboard.view']);
        Livewire::actingAs($user)
            ->test(ListFaqs::class)
            ->assertForbidden();

        $editor = $this->actor(['faq.view']);
        Livewire::actingAs($editor)
            ->test(ListFaqs::class)
            ->assertOk();
    }

    public function test_bulk_review_and_publication_keep_permissions_provenance_and_product_visibility_separate(): void
    {
        $editor = $this->actor(['faq.view', 'faq.edit']);
        $publisher = $this->actor(['faq.view', 'faq.publish']);
        $service = app(FaqPublicationService::class);
        $product = Product::factory()->create(['is_active' => true]);
        $otherProduct = Product::factory()->create(['is_active' => true]);
        $pending = $this->verifiedFaq(['question' => 'Câu hỏi kiểm tra duyệt hàng loạt?', 'is_active' => false]);
        $pending->update(['answer' => 'Câu trả lời kiểm tra duyệt hàng loạt.']);
        $product->faqs()->attach($pending->id);
        $approved = $service->approve($this->verifiedFaq(), $editor);
        $published = $service->publish($this->verifiedFaq(['is_global' => false]), $publisher);
        $noEvidence = Faq::factory()->create(['is_active' => true]);
        $url = route('product.show', $product->slug);
        $this->get($url)->assertOk()->assertDontSee($pending->question);

        Livewire::actingAs($publisher)->test(ListFaqs::class)
            ->assertTableBulkActionHidden('approve_selected')
            ->mountTableBulkAction('publish_selected', [$pending, $approved, $published])
            ->assertTableBulkActionMounted('publish_selected')
            ->callMountedTableBulkAction()
            ->assertNotified(Notification::make()->title('Đã xuất bản 1 FAQ')
                ->body('Bỏ qua 2 FAQ (1 Chưa duyệt, 1 Đã xuất bản). Lỗi 0 FAQ.')->warning());
        $this->assertSame('needs_review', $pending->fresh()->status);
        $this->assertSame($editor->id, $approved->fresh()->reviewed_by);
        $this->assertEquals($published->published_at, $published->fresh()->published_at);

        Livewire::actingAs($editor)->test(ListFaqs::class)
            ->assertTableBulkActionHidden('publish_selected')
            ->selectTableRecords([$pending])
            ->call('mountAction', 'publish_selected', [], ['table' => true, 'bulk' => true])
            ->assertSet('mountedActions', [])
            ->mountTableBulkAction('approve_selected', [$pending, $approved, $published, $noEvidence])
            ->assertTableBulkActionMounted('approve_selected')
            ->callMountedTableBulkAction()
            ->assertNotified(Notification::make()->title('Đã duyệt 1 FAQ')
                ->body('Bỏ qua 3 FAQ (2 Đã xuất bản, 1 Thiếu nguồn đã xác minh). Lỗi 0 FAQ.')->warning());
        $pending->refresh();
        $this->assertSame('approved', $pending->status);
        $this->assertFalse($pending->is_active);
        $this->assertSame($editor->id, $pending->reviewed_by);
        $this->assertNull($pending->published_at);
        $this->get($url)->assertDontSee($pending->question);

        $this->travel(2)->minutes();
        Livewire::actingAs($editor)->test(ListFaqs::class)
            ->callTableBulkAction('approve_selected', [$pending])
            ->assertNotified(Notification::make()->title('Đã duyệt 0 FAQ')
                ->body('Bỏ qua 1 FAQ (1 Đã duyệt). Lỗi 0 FAQ.')->warning());
        $this->assertEquals($pending->reviewed_at, $pending->fresh()->reviewed_at);

        Livewire::actingAs($publisher)->test(ListFaqs::class)
            ->callTableBulkAction('publish_selected', [$pending])
            ->assertNotified('Đã xuất bản 1 FAQ');
        $publishedAt = $pending->fresh()->published_at;
        $this->assertSame($editor->id, $pending->fresh()->reviewed_by);
        $this->assertEquals($pending->reviewed_at, $pending->fresh()->reviewed_at);
        $this->assertDatabaseHas('faq_revisions', ['faq_id' => $pending->id, 'actor_id' => $publisher->id]);
        $this->get($url)->assertSee($pending->question);
        $this->get(route('product.show', $otherProduct->slug))->assertDontSee($pending->question);

        $this->actor(['faq.view', 'faq.edit']);
        Livewire::test(ListFaqs::class)->callTableBulkAction('deactivate', [$pending]);
        $this->get($url)->assertDontSee($pending->question);
        $this->travel(2)->minutes();
        Livewire::actingAs($publisher)->test(ListFaqs::class)->callTableBulkAction('publish_selected', [$pending])
            ->assertNotified(Notification::make()->title('Đã xuất bản 0 FAQ')
                ->body('Bỏ qua 1 FAQ (1 Đã xuất bản). Lỗi 0 FAQ.')->warning());
        $this->assertEquals($publishedAt, $pending->fresh()->published_at);
        $this->assertFalse($pending->fresh()->is_active);
        $this->assertSame(1, DB::table('faq_revisions')->where('faq_id', $pending->id)->count());
    }

    public function test_bulk_select_all_preserves_search_filters_and_exclusions_across_chunks(): void
    {
        $actor = $this->actor(['faq.view', 'faq.edit', 'faq.publish']);
        $matching = collect(range(1, 115))->map(fn (int $number): Faq => $this->verifiedFaq([
            'question' => 'Kiểm tra điều hòa hàng loạt '.$number, 'group' => 'product', 'source_type' => 'imported',
        ]));
        $excluded = $matching->last();
        $noSearchMatch = $this->verifiedFaq(['question' => 'Câu hỏi riêng biệt?', 'group' => 'product', 'source_type' => 'imported']);
        $outsideFilter = $this->verifiedFaq(['question' => 'Kiểm tra điều hòa ngoài bộ lọc', 'group' => 'blog', 'source_type' => 'imported']);

        foreach (['approve_selected' => 'draft', 'publish_selected' => 'approved'] as $action => $startingStatus) {
            $page = Livewire::actingAs($actor)->test(ListFaqs::class)
                ->filterTable('status', $startingStatus)
                ->filterTable('group', 'product')
                ->searchTable('Kiểm tra điều hòa')
                ->assertCanSeeTableRecords([$matching->first()])
                ->assertCanNotSeeTableRecords([$excluded, $noSearchMatch, $outsideFilter])
                ->set('isTrackingDeselectedTableRecords', true)
                ->set('deselectedTableRecords', [(string) $excluded->id])
                ->mountTableBulkAction($action, [])
                ->assertTableBulkActionMounted($action);
            $operation = $action === 'approve_selected' ? 'Duyệt' : 'Xuất bản';
            $this->assertSame($operation.' 114 FAQ đã chọn', $page->instance()->getMountedAction()->getModalHeading());
            $page->callMountedTableBulkAction()
                ->assertNotified($action === 'approve_selected' ? 'Đã duyệt 114 FAQ' : 'Đã xuất bản 114 FAQ');
        }
        $this->assertSame(114, Faq::query()->published()->count());
        foreach ([$excluded, $noSearchMatch, $outsideFilter] as $untouched) {
            $this->assertSame('draft', $untouched->fresh()->status);
            $this->assertNull($untouched->fresh()->reviewed_at);
        }
    }

    public function test_bulk_publish_counts_an_individual_failure_and_continues(): void
    {
        $actor = $this->actor(['faq.view', 'faq.edit', 'faq.publish']);
        $service = app(FaqPublicationService::class);
        $failed = $service->approve($this->verifiedFaq(), $actor);
        $valid = $service->approve($this->verifiedFaq(), $actor);
        Exceptions::fake();
        Faq::saving(function (Faq $faq) use ($failed): void {
            if ($faq->id === $failed->id && $faq->status === 'published') {
                throw new \RuntimeException('Injected FAQ save failure');
            }
        });

        Livewire::actingAs($actor)->test(ListFaqs::class)
            ->callTableBulkAction('publish_selected', [$failed, $valid])
            ->assertNotified(Notification::make()->title('Đã xuất bản 1 FAQ')
                ->body('Bỏ qua 0 FAQ. Lỗi 1 FAQ.')->danger());
        Exceptions::assertReported(\RuntimeException::class);
        $this->assertSame('approved', $failed->fresh()->status);
        $this->assertSame('published', $valid->fresh()->status);
        $this->assertDatabaseMissing('faq_revisions', ['faq_id' => $failed->id]);
    }

    public function test_bulk_publication_rechecks_review_after_content_is_changed(): void
    {
        $actor = $this->actor(['faq.view', 'faq.edit', 'faq.publish']);
        $faq = app(FaqPublicationService::class)->approve($this->verifiedFaq(), $actor);
        $page = Livewire::actingAs($actor)->test(ListFaqs::class)
            ->mountTableBulkAction('publish_selected', [$faq]);
        $faq->update(['answer' => 'Nội dung mới cần được duyệt lại.']);

        $page->callMountedTableBulkAction()
            ->assertNotified(Notification::make()->title('Đã xuất bản 0 FAQ')
                ->body('Bỏ qua 1 FAQ (1 Chưa duyệt). Lỗi 0 FAQ.')->warning());
        $this->assertSame('needs_review', $faq->fresh()->status);
        $this->assertNull($faq->fresh()->reviewed_at);
        $this->assertDatabaseMissing('faq_revisions', ['faq_id' => $faq->id]);
    }

    public function test_bulk_review_and_publish_process_4016_selected_records(): void
    {
        $actor = $this->actor(['faq.view', 'faq.edit', 'faq.publish']);
        $template = $this->verifiedFaq(['is_active' => false, 'group' => 'large-bulk'])->getAttributes();
        unset($template['id']);
        $rows = collect(range(2, 4016))->map(fn (int $number): array => array_replace($template, [
            'question' => 'FAQ kiểm thử lô lớn '.$number,
            'content_fingerprint' => hash('sha256', 'large-bulk-'.$number),
        ]));
        foreach ($rows->chunk(100) as $chunk) {
            DB::table('faqs')->insert($chunk->all());
        }

        foreach (['approve_selected' => 'draft', 'publish_selected' => 'approved'] as $action => $status) {
            Livewire::actingAs($actor)->test(ListFaqs::class)
                ->filterTable('group', 'large-bulk')
                ->filterTable('status', $status)
                ->set('isTrackingDeselectedTableRecords', true)
                ->mountTableBulkAction($action, [])
                ->callMountedTableBulkAction()
                ->assertNotified($action === 'approve_selected' ? 'Đã duyệt 4016 FAQ' : 'Đã xuất bản 4016 FAQ');
        }
        $this->assertSame(4016, Faq::query()->published()->count());
        $this->assertSame(4016, DB::table('faq_revisions')->count());
    }

    private function verifiedFaq(array $attributes = []): Faq
    {
        return Faq::factory()->create($attributes + [
            'evidence' => ['verified' => true, 'sources' => [['label' => 'Tài liệu kỹ thuật']]],
        ])->fresh();
    }

    private function actor(array $permissions)
    {
        $user = UserFactory::new()->create(['is_active' => true]);
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $user->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }
}
