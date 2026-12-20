<?php

namespace App\Filament\Resources\Dealers\Pages;

use App\Filament\Resources\Dealers\DealerResource;
use App\Models\AiContentJob;
use App\Models\AiProvider;
use App\Services\AI\DealerAiWorkflowService;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Dealer\DealerSlugService;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditDealer extends EditRecord
{
    protected static string $resource = DealerResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->can('dealer.edit'), 403);

        return app(DealerSlugService::class)->save($record, $data);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dealer_ai_edit')->label('Sửa bản nháp AI')->icon('heroicon-o-pencil-square')
                ->authorize(fn () => (bool) auth()->user()?->can('dealer.edit') && (bool) auth()->user()?->can('ai_content_job.view'))
                ->visible(fn () => filled(app(DealerAiWorkflowService::class)->latest($this->record)?->output_meta)
                    && ! data_get(app(DealerAiWorkflowService::class)->latest($this->record)?->input_payload, 'applied_at'))
                ->schema(function () {
                    $job = app(DealerAiWorkflowService::class)->latest($this->record);
                    $components = $this->draftIdentityFields();
                    foreach ((array) data_get($job->output_meta, 'fields', []) as $field) {
                        if (in_array($field, DealerAiWorkflowService::FIELDS, true)) {
                            $components[] = Textarea::make('content.'.$field)
                                ->label(config('ai-dealer.fields.'.$field))->default(data_get($job->output_meta, 'generated.'.$field))->required()->rows($field === 'description' ? 8 : 3);
                        }
                    }

                    return $components;
                })->action(function (array $data) {
                    app(DealerAiWorkflowService::class)->edit($this->pinnedDraft($data), auth()->user(), $data['content']);
                    Notification::make()->success()->title('Đã lưu bản nháp; cần duyệt lại')->send();
                }),
            Action::make('dealer_ai_reject')->label('Từ chối bản nháp AI')->color('gray')
                ->authorize(fn () => (bool) auth()->user()?->can('dealer.edit') && (bool) auth()->user()?->can('ai_content_job.view'))
                ->visible(fn () => in_array(app(DealerAiWorkflowService::class)->latest($this->record)?->status?->value, ['completed_verified', 'completed_with_warnings', 'reviewed'], true)
                    && ! data_get(app(DealerAiWorkflowService::class)->latest($this->record)?->input_payload, 'applied_at'))
                ->schema(fn () => [...$this->draftIdentityFields(), Textarea::make('reason')->label('Lý do')->required()->maxLength(1000)])
                ->action(fn (array $data) => app(DealerAiWorkflowService::class)->reject($this->pinnedDraft($data), auth()->user(), $data['reason'])),
            Action::make('dealer_ai_generate')->label('Tạo nội dung AI')->icon('heroicon-o-sparkles')->color('info')
                ->authorize(fn () => (bool) auth()->user()?->can('dealer.edit') && (bool) auth()->user()?->can('ai_content_job.create'))
                ->requiresConfirmation()->modalHeading('Tạo bản nháp nội dung Đại lý')
                ->modalDescription('AI chỉ tạo bản nháp. Dữ liệu Đại lý chưa bị thay đổi cho đến khi bạn duyệt và Apply từng trường.')
                ->form(function () {
                    $settings = app(DealerOnboardingSettings::class);
                    $fields = app(DealerAiWorkflowService::class)->fieldOptions($settings);

                    return [
                        Select::make('routing_mode')->label('Chọn model')->options(['auto' => 'AUTO', 'preferred' => 'Preferred', 'manual' => 'Manual'])->default('auto')->required(),
                        Select::make('provider_id')->label('Provider / model')->options(fn () => AiProvider::where('status', 'active')->get()->mapWithKeys(fn ($p) => [$p->id => $p->name.' / '.$p->model])->all()),
                        TextInput::make('max_cost_usd')->label('Trần chi phí USD')->numeric()->minValue(0)->maxValue(100),
                        CheckboxList::make('fields')->label('Trường cần tạo')->options($fields)->default(array_keys($fields))->required()->columns(2)
                            ->helperText('Chọn tất cả hoặc từng trường để tạo lại riêng.'),
                        Select::make('mode')->label('Chế độ')->options(config('ai-dealer.types'))->default('professional')->required(),
                        Select::make('tone')->label('Văn phong')->options(config('ai-dealer.tones'))->default((string) $settings->get('ai_default_tone'))->required(),
                        Select::make('template')->label('Prompt template')->options(config('ai-dealer.prompt_templates'))->default((string) $settings->get('ai_default_prompt'))->required(),
                        Select::make('length')->label('Độ dài')->options(collect(config('ai-dealer.lengths'))->mapWithKeys(fn ($meta, $id) => [$id => $meta['label']])->all())->default((string) $settings->get('ai_default_length'))->required(),
                        TextInput::make('keywords')->label('Từ khóa nội bộ')->maxLength(255),
                        Textarea::make('focus')->label('Trọng tâm')->maxLength(1000)->rows(2),
                        Textarea::make('review_notes')->label('Ghi chú duyệt')->maxLength(1000)->rows(2),
                        Placeholder::make('research_status')->label('Nghiên cứu Web')->content('Không có search adapter trong gateway. Bản nháp chỉ dùng dữ liệu nội bộ; không bịa bằng chứng ngoài.'),
                        Placeholder::make('review_contract')->label('Duyệt bắt buộc')->content('Apply luôn yêu cầu duyệt. Cấu hình tắt review bị bỏ qua (mandatory_contract).'),
                    ];
                })
                ->action(function (array $data): void {
                    try {
                        $job = app(DealerAiWorkflowService::class)->create(
                            $this->record, auth()->user(), (array) $data['fields'], $data['mode'], $data['tone'], $data['template'],
                            (bool) ($data['research'] ?? false), array_intersect_key($data, array_flip(['routing_mode', 'provider_id', 'max_cost_usd'])),
                            array_intersect_key($data, array_flip(['length', 'keywords', 'focus', 'review_notes']))
                        );
                        Notification::make()->success()->title('Đã tạo yêu cầu AI')->body("Bản nháp #{$job->id} đang chờ worker xử lý.")->send();
                    } catch (\Throwable $error) {
                        Notification::make()->danger()->title('Không thể tạo bản nháp')->body($error->getMessage())->persistent()->send();
                    }
                }),
            Action::make('dealer_ai_review')->label('Xem bản nháp AI')->icon('heroicon-o-eye')->color('gray')
                ->authorize(fn () => (bool) auth()->user()?->can('dealer.edit') && (bool) auth()->user()?->can('ai_content_job.view'))
                ->visible(fn () => (bool) app(DealerAiWorkflowService::class)->latest($this->record)?->output_meta)
                ->modalSubmitAction(false)->modalContent(fn () => view('filament.dealers.ai-preview', ['job' => app(DealerAiWorkflowService::class)->latest($this->record)])),
            Action::make('dealer_ai_approve')->label('Duyệt bản nháp AI')->icon('heroicon-o-check')->color('warning')
                ->authorize(fn () => (bool) auth()->user()?->can('dealer.edit') && (bool) auth()->user()?->can('ai_content_job.view'))
                ->visible(fn () => in_array(app(DealerAiWorkflowService::class)->latest($this->record)?->status?->value, ['completed', 'completed_verified', 'completed_with_warnings'], true))
                ->requiresConfirmation()->schema(fn () => $this->draftIdentityFields())->action(function (array $data): void {
                    try {
                        app(DealerAiWorkflowService::class)->approve($this->pinnedDraft($data), auth()->user());
                        Notification::make()->success()->title('Đã duyệt bản nháp Đại lý')->send();
                    } catch (\Throwable $error) {
                        Notification::make()->danger()->title('Duyệt thất bại')->body($error->getMessage())->persistent()->send();
                    }
                }),
            Action::make('dealer_ai_apply')->label('Duyệt & Apply AI')->icon('heroicon-o-check-badge')->color('success')
                ->authorize(fn () => (bool) auth()->user()?->can('dealer.edit') && (bool) auth()->user()?->can('ai_content_job.view'))
                ->visible(fn () => app(DealerAiWorkflowService::class)->latest($this->record)?->status?->value === 'reviewed')
                ->form(fn () => [...$this->draftIdentityFields(), CheckboxList::make('fields')->label('Trường sẽ Apply')->options(fn () => array_intersect_key(config('ai-dealer.fields'), array_flip((array) data_get(app(DealerAiWorkflowService::class)->latest($this->record)->output_meta, 'fields', []))))->default(fn () => (array) data_get(app(DealerAiWorkflowService::class)->latest($this->record)->output_meta, 'fields', []))->required()])
                ->action(function (array $data): void {
                    try {
                        app(DealerAiWorkflowService::class)->apply($this->pinnedDraft($data), auth()->user(), (array) $data['fields']);
                        $this->record->refresh();
                        $this->fillForm();
                        Notification::make()->success()->title('Đã Apply nội dung Đại lý')->send();
                    } catch (\Throwable $error) {
                        Notification::make()->danger()->title('Apply thất bại')->body($error->getMessage())->persistent()->send();
                    }
                }),
        ];
    }

    private function draftIdentityFields(): array
    {
        $job = app(DealerAiWorkflowService::class)->latest($this->record);

        return [
            Hidden::make('draft_id')->default($job?->id)->required(),
            Hidden::make('draft_hash')->default($job ? app(DealerAiWorkflowService::class)->draftHash($job) : '')->required(),
        ];
    }

    private function pinnedDraft(array $data): AiContentJob
    {
        $job = AiContentJob::findOrFail($data['draft_id']);
        abort_unless((int) data_get($job->input_payload, 'target_dealer_id') === $this->record->id, 403);
        if (! hash_equals((string) $data['draft_hash'], app(DealerAiWorkflowService::class)->draftHash($job))) {
            throw new \RuntimeException('DEALER_AI_DRAFT_STALE');
        }

        return $job;
    }
}
