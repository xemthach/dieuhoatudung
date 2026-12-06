<?php

namespace App\Filament\Resources\Shared\Forms;

use App\Models\AiContentJob;
use App\Models\AiProductDraft;
use App\Models\MediaFile;
use App\Models\Post;
use App\Services\AI\AiProductContentStateResolver;
use App\Services\AI\ContentDraftEditor;
use App\Services\AI\ContentTask;
use App\Services\AI\PostAiWorkflowService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class ContentStudioActions
{
    public static function make(string $kind): array
    {
        $permission = $kind === 'post' ? 'post.edit' : 'product.ai_generate';
        $visible = fn (Model $record) => data_get(self::studio(self::draft($record)), 'sections') !== null;

        return [
            Action::make('preview_studio_article')->label('Xem bài viết và ảnh')->icon('heroicon-o-eye')
                ->authorize(fn () => (bool) auth()->user()?->can($permission))->visible($visible)
                ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Đóng')
                ->modalContent(fn (Model $record) => view('filament.partials.content-studio-preview', [
                    'studio' => self::studio(self::draft($record)),
                ])),
            Action::make('edit_studio_sections')->label('Sửa section và ảnh')->icon('heroicon-o-pencil-square')
                ->authorize(fn () => (bool) auth()->user()?->can($permission))->visible($visible)
                ->modalWidth('5xl')
                ->schema(fn (Model $record) => [
                    Hidden::make('expected_hash')->default(self::hash(self::draft($record))),
                    Repeater::make('sections')->label('Các phần trong bản nháp')
                        ->default(app(ContentDraftEditor::class)->sections(self::studio(self::draft($record))))
                        ->addable(false)->deletable(false)->reorderableWithButtons()
                        ->schema([
                            Hidden::make('id'), TextInput::make('heading')->label('Tiêu đề')->required()->maxLength(255),
                            RichEditor::make('html')->label('Nội dung')->required()->toolbarButtons(['bold', 'italic', 'bulletList', 'orderedList', 'h3', 'link', 'undo', 'redo']),
                            Select::make('media_id')->label('Ảnh thư viện')->searchable()
                                ->options(fn () => MediaFile::whereNotNull('content_evidence_json')->get(['id', 'path', 'original_name'])
                                    ->mapWithKeys(fn ($media) => [$media->id => $media->original_name ?: $media->path])->all()),
                            TextInput::make('alt')->label('Alt text')->maxLength(255),
                            TextInput::make('caption')->label('Chú thích')->maxLength(1000),
                        ]),
                ])
                ->action(function (Model $record, array $data) {
                    try {
                        self::save(self::draft($record), $data['sections'], $data['expected_hash']);
                        Notification::make()->success()->title('Đã lưu bản nháp chỉnh sửa')->send();
                    } catch (\RuntimeException $error) {
                        Notification::make()->danger()->title('Chưa thể lưu bản nháp')->body(ContentTask::errorMessage($error))->persistent()->send();
                    }
                }),
            Action::make('rewrite_studio_section')->label('Tạo lại một section')->icon('heroicon-o-arrow-path')
                ->authorize(fn () => (bool) auth()->user()?->can($kind === 'post' ? 'ai_content_job.create' : 'product.ai_generate')
                    && (bool) auth()->user()?->can($permission))
                ->visible($visible)->requiresConfirmation()
                ->schema(fn (Model $record) => [
                    Hidden::make('expected_hash')->default(self::hash(self::draft($record))),
                    Hidden::make('operation_id')->default((string) Str::uuid()),
                    Select::make('section_id')->label('Phần cần biên tập')
                        ->options(collect(self::studio(self::draft($record))['sections'])->pluck('heading', 'id')->all())->required(),
                    Textarea::make('instruction')->label('Yêu cầu')->required()->maxLength(4000),
                ])
                ->action(function (Model $record, array $data) {
                    try {
                        $draft = self::draft($record);
                        if (! $draft) {
                            throw new \RuntimeException('CONTENT_DRAFT_NOT_EDITABLE');
                        }
                        app(ContentDraftEditor::class)->rewriteDraft($draft, auth()->user(), $data['section_id'], $data['instruction'],
                            $data['expected_hash'], 'section-'.$draft->getTable().'-'.$draft->id.'-'.$data['operation_id']);
                        Notification::make()->success()->title('Đã cập nhật section trong bản nháp')->send();
                    } catch (\RuntimeException $error) {
                        Notification::make()->danger()->title('Chưa thể tạo lại section')->body(ContentTask::errorMessage($error))->persistent()->send();
                    }
                }),
        ];
    }

    private static function draft(Model $record): AiContentJob|AiProductDraft|null
    {
        return $record instanceof Post ? app(PostAiWorkflowService::class)->latestForPost($record)
            : app(AiProductContentStateResolver::class)->reviewableDraft($record);
    }

    private static function studio(AiContentJob|AiProductDraft|null $draft): array
    {
        return $draft instanceof AiContentJob ? (data_get($draft->output_meta, 'studio') ?? [])
            : (data_get($draft?->token_usage_json, 'studio') ?? []);
    }

    private static function hash(AiContentJob|AiProductDraft|null $draft): string
    {
        return hash('sha256', $draft instanceof AiContentJob ? $draft->output_draft : json_encode($draft?->normalized_output_json));
    }

    private static function save(AiContentJob|AiProductDraft $draft, array $sections, string $hash, ?array $request = null): void
    {
        $editor = app(ContentDraftEditor::class);
        $draft instanceof AiContentJob ? $editor->saveBlog($draft, auth()->user(), $sections, $hash, $request)
            : $editor->saveProduct($draft, auth()->user(), $sections, $hash, $request);
    }
}
