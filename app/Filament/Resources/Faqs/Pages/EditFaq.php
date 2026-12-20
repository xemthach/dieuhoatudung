<?php

namespace App\Filament\Resources\Faqs\Pages;

use App\Filament\Resources\Faqs\FaqResource;
use App\Services\Faq\FaqAdminActionService;
use App\Services\Faq\FaqPublicationService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class EditFaq extends EditRecord
{
    protected static string $resource = FaqResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $raw = $this->form->getRawState();
        $json = trim((string) ($raw['provenance_json'] ?? ''));
        if ($json !== '') {
            $decoded = json_decode($json, true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages(['provenance_json' => 'Provenance phải là JSON object.']);
            }
            $data['provenance'] = $decoded;
        }

        $evidence = $data['evidence'] ?? [];
        if (! is_array($evidence)) {
            $evidence = [];
        }
        $sources = array_values(array_filter(
            is_array($evidence['sources'] ?? null) ? $evidence['sources'] : [],
            fn ($row) => is_array($row) && (filled($row['url'] ?? null) || filled($row['label'] ?? null))
        ));
        $data['evidence'] = [
            'verified' => (bool) ($evidence['verified'] ?? false),
            'sources' => $sources,
        ];

        unset($data['status'], $data['reviewed_by'], $data['reviewed_at'], $data['published_at']);

        return $data;
    }

    protected function getHeaderActions(): array
    {
        $admin = app(FaqAdminActionService::class);

        return [
            Action::make('publish')
                ->label('Duyệt & xuất bản')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn (): bool => (bool) auth()->user()?->can('faq.publish'))
                ->requiresConfirmation()
                ->modalDescription('Xuất bản chỉ khi evidence.verified=true và sources không rỗng. Không dùng checkbox evidence để tự duyệt fact AI.')
                ->action(function (): void {
                    $this->save();
                    try {
                        app(FaqPublicationService::class)->publish($this->getRecord()->fresh(), auth()->user());
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->danger()
                            ->title('Không xuất bản được')
                            ->body(collect($exception->errors())->flatten()->implode(' '))
                            ->send();

                        return;
                    }
                    $this->refreshFormData([
                        'status', 'is_active', 'reviewed_by', 'reviewed_at', 'published_at', 'version',
                    ]);
                    Notification::make()->success()->title('FAQ đã xuất bản')->send();
                }),
            Action::make('duplicate')
                ->label('Nhân bản nháp')
                ->icon('heroicon-o-document-duplicate')
                ->visible(fn (): bool => (bool) auth()->user()?->can('faq.create'))
                ->requiresConfirmation()
                ->action(function () use ($admin) {
                    $copy = $admin->duplicateAsDraft($this->getRecord());

                    return redirect(FaqResource::getUrl('edit', ['record' => $copy]));
                }),
            Action::make('activate')
                ->label('Kích hoạt')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => ! $this->getRecord()->is_active && (bool) auth()->user()?->can('faq.edit'))
                ->action(function () use ($admin): void {
                    $admin->setActive($this->getRecord(), true);
                    $this->refreshFormData(['is_active', 'status']);
                    Notification::make()->success()->title('Đã bật is_active (không xuất bản)')->send();
                }),
            Action::make('deactivate')
                ->label('Tắt kích hoạt')
                ->icon('heroicon-o-x-circle')
                ->color('warning')
                ->visible(fn (): bool => (bool) $this->getRecord()->is_active && (bool) auth()->user()?->can('faq.edit'))
                ->action(function () use ($admin): void {
                    $admin->setActive($this->getRecord(), false);
                    $this->refreshFormData(['is_active', 'status']);
                    Notification::make()->success()->title('Đã tắt is_active')->send();
                }),
            Action::make('public_preview')
                ->label('Xem công khai')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->visible(fn (): bool => $admin->isPubliclyPreviewable($this->getRecord()))
                ->url(fn (): ?string => $admin->publicPreviewUrl($this->getRecord()))
                ->openUrlInNewTab(),
            Action::make('history')
                ->label('Lịch sử')
                ->icon('heroicon-o-clock')
                ->modalSubmitAction(false)
                ->modalContent(function () use ($admin): HtmlString {
                    $rows = $admin->revisions($this->getRecord());
                    if ($rows === []) {
                        return new HtmlString('<p>Chưa có bản ghi faq_revisions.</p>');
                    }
                    $html = '<ul>';
                    foreach ($rows as $row) {
                        $html .= '<li>v'.e((string) ($row['version'] ?? '')).' — '
                            .e((string) ($row['created_at'] ?? '')).'</li>';
                    }
                    $html .= '</ul>';

                    return new HtmlString($html);
                }),
            Action::make('ai_review')
                ->label('Hồ sơ AI')
                ->icon('heroicon-o-cpu-chip')
                ->visible(fn (): bool => $this->getRecord()->source_type === 'ai')
                ->modalSubmitAction(false)
                ->modalContent(function (): HtmlString {
                    $record = $this->getRecord();
                    $provenance = is_array($record->provenance) ? json_encode($record->provenance, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '';
                    $evidence = is_array($record->evidence) ? json_encode($record->evidence, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '';

                    return new HtmlString(
                        '<p>Nguồn: '.e((string) $record->source_type).' — trạng thái: '.e((string) $record->status).'</p>'
                        .'<pre>'.e($provenance).'</pre><pre>'.e($evidence).'</pre>'
                    );
                }),
            DeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
