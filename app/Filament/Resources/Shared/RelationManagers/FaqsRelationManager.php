<?php

namespace App\Filament\Resources\Shared\RelationManagers;

use Filament\Actions\AttachAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared FaqsRelationManager — attach existing FAQs to any entity.
 * Register this in the getRelations() of each Resource.
 */
class FaqsRelationManager extends RelationManager
{
    protected static string $relationship = 'faqs';

    protected static ?string $title = 'Câu hỏi thường gặp (FAQ)';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! parent::canViewForRecord($ownerRecord, $pageClass)) {
            return false;
        }

        return (bool) auth()->user()?->can('faq.view');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('sort_order')
                ->label('Thứ tự trong trang này')
                ->numeric()
                ->default(0),
        ]);
    }

    public function table(Table $table): Table
    {
        $canEditFaq = fn (): bool => (bool) auth()->user()?->can('faq.edit');
        $canAttach = fn (): bool => (bool) (auth()->user()?->can('faq.edit') || auth()->user()?->can('faq.create'));

        return $table
            ->recordTitleAttribute('question')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('question')
                    ->label('Câu hỏi')
                    ->limit(60)
                    ->searchable(),

                TextColumn::make('status')
                    ->label('Trạng thái')
                    ->badge(),

                TextColumn::make('group')
                    ->label('Nhóm')
                    ->badge()
                    ->color('gray')
                    ->toggleable(),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),

                TextColumn::make('pivot.sort_order')
                    ->label('Thứ tự')
                    ->sortable(),
            ])
            ->defaultSort('pivot_sort_order', 'asc')
            ->headerActions([
                AttachAction::make()
                    ->preloadRecordSelect()
                    ->recordSelectSearchColumns(['question', 'group'])
                    ->visible($canAttach)
                    ->form(fn (AttachAction $action): array => [
                        $action->getRecordSelect(),
                        TextInput::make('sort_order')
                            ->label('Thứ tự trong trang này')
                            ->numeric()
                            ->default(0),
                    ]),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Sửa thứ tự (pivot)')
                    ->visible($canEditFaq)
                    ->form([
                        TextInput::make('sort_order')
                            ->label('Thứ tự trong trang này')
                            ->numeric()
                            ->default(0),
                    ]),
                DetachAction::make()
                    ->visible($canEditFaq),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DetachBulkAction::make()
                        ->visible($canEditFaq),
                ]),
            ]);
    }
}
