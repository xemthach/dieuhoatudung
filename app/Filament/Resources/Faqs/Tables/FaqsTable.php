<?php

namespace App\Filament\Resources\Faqs\Tables;

use App\Filament\Resources\Faqs\Pages\ListFaqs;
use App\Models\Faq;
use App\Models\FaqTopic;
use App\Services\Faq\FaqAdminActionService;
use App\Services\Faq\FaqPublicationService;
use App\Services\Faq\FaqSchema;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class FaqsTable
{
    public static function configure(Table $table): Table
    {
        if (! app(FaqSchema::class)->ready()) {
            return $table
                ->description('Migration FAQ chưa hoàn tất. Danh sách đang ở chế độ chỉ đọc.')
                ->columns([
                    TextColumn::make('question')->label('Câu hỏi')->searchable()->limit(80),
                    TextColumn::make('group')->label('Nhóm'),
                    TextColumn::make('sort_order')->numeric()->sortable(),
                    IconColumn::make('is_active')->label('Active (legacy)')->boolean(),
                ])
                ->filters([])
                ->recordActions([])
                ->toolbarActions([])
                ->recordUrl(null);
        }

        $admin = app(FaqAdminActionService::class);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('topics')->withCount([
                'products', 'posts', 'brands', 'productCategories', 'postCategories', 'caseStudies',
            ]))
            ->columns([
                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'approved' ? 'Đã duyệt' : $state)
                    ->color(fn (string $state): string => match ($state) {
                        'published' => 'success',
                        'needs_review' => 'warning',
                        'approved' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('source_type')
                    ->label('Nguồn')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('group')
                    ->label('Nhóm')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                TextColumn::make('question')
                    ->label('Câu hỏi')
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('answer')
                    ->label('Xem trước câu trả lời')
                    ->limit(80)
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('relation_context')
                    ->label('Ngữ cảnh gắn')
                    ->state(fn (Faq $record): string => self::relationContextLabel($record))
                    ->toggleable(),
                IconColumn::make('is_global')
                    ->label('Global')
                    ->boolean()
                    ->toggleable(),
                IconColumn::make('is_featured')
                    ->label('Nổi bật')
                    ->boolean()
                    ->toggleable(),
                TextColumn::make('editorial_priority')
                    ->label('Ưu tiên')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('version')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('topics.name')
                    ->label('Chủ đề')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('sort_order')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'draft' => 'draft',
                        'needs_review' => 'needs_review',
                        'approved' => 'Đã duyệt',
                        'published' => 'published',
                    ]),
                SelectFilter::make('source_type')
                    ->options([
                        'editorial' => 'editorial',
                        'imported' => 'imported',
                        'ai' => 'ai',
                    ]),
                SelectFilter::make('group')
                    ->label('Nhóm')
                    ->options(fn (): array => Faq::query()
                        ->whereNotNull('group')
                        ->where('group', '!=', '')
                        ->orderBy('group')
                        ->pluck('group', 'group')
                        ->all()),
                SelectFilter::make('relation_context')
                    ->label('Ngữ cảnh gắn')
                    ->options([
                        'product' => 'Sản phẩm',
                        'post' => 'Bài viết',
                        'brand' => 'Thương hiệu',
                        'product_category' => 'Danh mục SP',
                        'post_category' => 'Danh mục bài',
                        'case_study' => 'Dự án',
                        'unattached' => 'Chưa gắn',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (! filled($value)) {
                            return $query;
                        }
                        if ($value === 'unattached') {
                            return $query->whereDoesntHave('products')
                                ->whereDoesntHave('posts')
                                ->whereDoesntHave('brands')
                                ->whereDoesntHave('productCategories')
                                ->whereDoesntHave('postCategories')
                                ->whereDoesntHave('caseStudies');
                        }
                        $map = [
                            'product' => 'products',
                            'post' => 'posts',
                            'brand' => 'brands',
                            'product_category' => 'productCategories',
                            'post_category' => 'postCategories',
                            'case_study' => 'caseStudies',
                        ];
                        $relation = $map[$value] ?? null;

                        return $relation ? $query->whereHas($relation) : $query;
                    }),
                TernaryFilter::make('is_active')
                    ->label('Active'),
                TernaryFilter::make('is_global')
                    ->label('Global'),
                TernaryFilter::make('is_featured')
                    ->label('Nổi bật'),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('duplicate')
                    ->label('Nhân bản nháp')
                    ->icon('heroicon-o-document-duplicate')
                    ->visible(fn (): bool => (bool) auth()->user()?->can('faq.create'))
                    ->requiresConfirmation()
                    ->modalDescription('Tạo bản nháp mới, gắn lại pivot hiện có. Không xuất bản.')
                    ->action(function (Faq $record) use ($admin): void {
                        $copy = $admin->duplicateAsDraft($record);
                        Notification::make()->success()->title('Đã nhân bản FAQ #'.$copy->id.' (draft)')->send();
                    }),
                Action::make('activate')
                    ->label('Kích hoạt')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Faq $record): bool => ! $record->is_active && (bool) auth()->user()?->can('faq.edit'))
                    ->action(function (Faq $record) use ($admin): void {
                        $admin->setActive($record, true);
                        Notification::make()->success()->title('Đã bật is_active (không xuất bản)')->send();
                    }),
                Action::make('deactivate')
                    ->label('Tắt kích hoạt')
                    ->icon('heroicon-o-x-circle')
                    ->color('warning')
                    ->visible(fn (Faq $record): bool => (bool) $record->is_active && (bool) auth()->user()?->can('faq.edit'))
                    ->action(function (Faq $record) use ($admin): void {
                        $admin->setActive($record, false);
                        Notification::make()->success()->title('Đã tắt is_active')->send();
                    }),
                Action::make('public_preview')
                    ->label('Xem công khai')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->visible(fn (Faq $record): bool => $admin->isPubliclyPreviewable($record))
                    ->url(fn (Faq $record): ?string => $admin->publicPreviewUrl($record))
                    ->openUrlInNewTab(),
                Action::make('history')
                    ->label('Lịch sử')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->visible(fn (): bool => (bool) auth()->user()?->can('faq.view'))
                    ->modalHeading('Lịch sử phiên bản')
                    ->modalSubmitAction(false)
                    ->modalContent(function (Faq $record) use ($admin): HtmlString {
                        $rows = $admin->revisions($record);
                        if ($rows === []) {
                            return new HtmlString('<p>Chưa có bản ghi faq_revisions. Xuất bản sẽ lưu snapshot.</p>');
                        }
                        $html = '<ul>';
                        foreach ($rows as $row) {
                            $html .= '<li>v'.e((string) ($row['version'] ?? '')).' — actor '
                                .e((string) ($row['actor_id'] ?? '')).' — '
                                .e((string) ($row['created_at'] ?? '')).'</li>';
                        }
                        $html .= '</ul>';

                        return new HtmlString($html);
                    }),
                Action::make('ai_review')
                    ->label('Hồ sơ AI')
                    ->icon('heroicon-o-cpu-chip')
                    ->color('gray')
                    ->visible(fn (Faq $record): bool => $record->source_type === 'ai' && (bool) auth()->user()?->can('faq.view'))
                    ->modalHeading('Hồ sơ ứng viên AI')
                    ->modalSubmitAction(false)
                    ->modalContent(function (Faq $record): HtmlString {
                        $provenance = is_array($record->provenance) ? json_encode($record->provenance, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '';
                        $evidence = is_array($record->evidence) ? json_encode($record->evidence, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '';

                        return new HtmlString(
                            '<p>Nguồn: '.e((string) $record->source_type).' — trạng thái: '.e((string) $record->status).'</p>'
                            .'<p>Bật is_active hoặc evidence.verified không xuất bản FAQ.</p>'
                            .'<pre>'.e($provenance).'</pre>'
                            .'<pre>'.e($evidence).'</pre>'
                        );
                    }),
                DeleteAction::make()
                    ->visible(fn (): bool => (bool) auth()->user()?->can('faq.delete')),
                RestoreAction::make()
                    ->visible(fn (): bool => (bool) auth()->user()?->can('faq.delete')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::publicationBulkAction(publish: false),
                    self::publicationBulkAction(publish: true),
                    BulkAction::make('activate')
                        ->label('Kích hoạt')
                        ->icon('heroicon-o-check-circle')
                        ->visible(fn (): bool => (bool) auth()->user()?->can('faq.edit'))
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) use ($admin): void {
                            foreach ($records as $record) {
                                $admin->setActive($record, true);
                            }
                            Notification::make()->success()->title('Đã bật is_active (không xuất bản)')->send();
                        }),
                    BulkAction::make('deactivate')
                        ->label('Tắt kích hoạt')
                        ->icon('heroicon-o-x-circle')
                        ->visible(fn (): bool => (bool) auth()->user()?->can('faq.edit'))
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) use ($admin): void {
                            foreach ($records as $record) {
                                $admin->setActive($record, false);
                            }
                            Notification::make()->success()->title('Đã tắt is_active')->send();
                        }),
                    BulkAction::make('assign_topics')
                        ->label('Gán chủ đề')
                        ->icon('heroicon-o-tag')
                        ->visible(fn (): bool => (bool) auth()->user()?->can('faq.edit'))
                        ->form([
                            Select::make('topic_ids')
                                ->label('Chủ đề')
                                ->multiple()
                                ->required()
                                ->options(fn (): array => FaqTopic::query()->orderBy('name')->pluck('name', 'id')->all()),
                        ])
                        ->action(function (Collection $records, array $data) use ($admin): void {
                            $admin->assignTopics($records, $data['topic_ids'] ?? []);
                            Notification::make()->success()->title('Đã gán chủ đề')->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }

    private static function publicationBulkAction(bool $publish): BulkAction
    {
        $operation = $publish ? 'Xuất bản' : 'Duyệt';
        $permission = $publish ? 'faq.publish' : 'faq.edit';

        return BulkAction::make($publish ? 'publish_selected' : 'approve_selected')
            ->label($operation.' FAQ đã chọn')
            ->icon($publish ? 'heroicon-o-globe-alt' : 'heroicon-o-check-badge')
            ->authorize($permission)
            ->fetchSelectedRecords(false)
            ->requiresConfirmation()
            ->modalHeading(fn (BulkAction $action): string => $operation.' '.$action->getSelectedRecords()->count().' FAQ đã chọn')
            ->modalDescription($publish
                ? 'Chỉ xuất bản FAQ đã duyệt và có nguồn xác minh. FAQ chưa duyệt sẽ được bỏ qua.'
                : 'Ghi nhận duyệt cho các FAQ có nguồn xác minh. Bạn có thể xuất bản sau.')
            ->modalSubmitActionLabel($operation)
            ->deselectRecordsAfterCompletion()
            ->action(function (BulkAction $action, ListFaqs $livewire, FaqPublicationService $publication) use ($publish, $permission): void {
                Gate::authorize($permission);
                $actor = auth()->user();
                $processed = $failed = 0;
                $skipped = [];

                // Snapshot only the IDs from Filament's filtered selection before changing statuses.
                foreach ($action->getSelectedRecords()->chunk(100) as $ids) {
                    $records = Faq::query()->whereKey($ids->all())->get(['id', 'version'])->keyBy('id');
                    foreach ($ids as $id) {
                        try {
                            $faq = $records->get($id) ?? throw (new ModelNotFoundException())->setModel(Faq::class, [$id]);
                            $result = $publish ? $publication->publishApproved($faq, $actor) : $publication->approve($faq, $actor);
                            if ($result->wasChanged('status')) {
                                $processed++;

                                continue;
                            }
                            $reason = $result->status === 'published' ? 'Đã xuất bản' : 'Đã duyệt';
                        } catch (ModelNotFoundException) {
                            $reason = 'Đã xóa hoặc không còn tồn tại';
                        } catch (AuthorizationException) {
                            $reason = 'Không có quyền';
                        } catch (ValidationException $exception) {
                            $reason = collect($exception->errors())->flatten()->first();
                        } catch (\Throwable $exception) {
                            report($exception);
                            $failed++;

                            continue;
                        }
                        $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
                    }
                }

                $livewire->flushCachedTableRecords();
                $details = collect($skipped)->map(fn (int $count, string $reason): string => $count.' '.$reason)->implode(', ');
                Notification::make()
                    ->title(($publish ? 'Đã xuất bản ' : 'Đã duyệt ').$processed.' FAQ')
                    ->body('Bỏ qua '.array_sum($skipped).' FAQ'.($details === '' ? '' : ' ('.$details.')').'. Lỗi '.$failed.' FAQ.')
                    ->status($failed > 0 ? 'danger' : ($skipped === [] ? 'success' : 'warning'))
                    ->send();
            });
    }

    private static function relationContextLabel(Faq $record): string
    {
        $parts = [];
        foreach ([
            'products_count' => 'SP',
            'posts_count' => 'bài',
            'brands_count' => 'TH',
            'product_categories_count' => 'DM SP',
            'post_categories_count' => 'DM bài',
            'case_studies_count' => 'dự án',
        ] as $count => $label) {
            $n = (int) ($record->{$count} ?? 0);
            if ($n > 0) {
                $parts[] = $n.' '.$label;
            }
        }

        return $parts === [] ? '—' : implode(', ', $parts);
    }
}
