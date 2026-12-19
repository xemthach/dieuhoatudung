<?php

namespace App\Filament\Resources\Faqs;

use App\Filament\Resources\Faqs\Pages\CreateFaq;
use App\Filament\Resources\Faqs\Pages\EditFaq;
use App\Filament\Resources\Faqs\Pages\ListFaqs;
use App\Filament\Resources\Faqs\Schemas\FaqForm;
use App\Filament\Resources\Faqs\Tables\FaqsTable;
use App\Filament\Traits\HasResourcePermissions;
use App\Models\Faq;
use App\Services\Faq\FaqSchema;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class FaqResource extends Resource
{
    use HasResourcePermissions;

    protected static array $permissionMap = [
        'viewAny' => 'faq.view',
        'create' => 'faq.create',
        'edit' => 'faq.edit',
        'delete' => 'faq.delete',
    ];

    protected static ?string $model = Faq::class;

    public static function getNavigationGroup(): ?string
    {
        return 'Nội dung';
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static ?string $navigationLabel = 'Câu hỏi thường gặp';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'question';

    public static function form(Schema $schema): Schema
    {
        abort_unless(app(FaqSchema::class)->ready(), 403, 'Migration FAQ chưa hoàn tất.');

        return FaqForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FaqsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFaqs::route('/'),
            'create' => CreateFaq::route('/create'),
            'edit' => EditFaq::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return app(FaqSchema::class)->ready()
            && (auth()->user()?->can('faq.create') ?? false);
    }

    public static function canEdit($record): bool
    {
        return app(FaqSchema::class)->ready()
            && (auth()->user()?->can('faq.edit') ?? false);
    }

    public static function canDelete($record): bool
    {
        return app(FaqSchema::class)->ready()
            && (auth()->user()?->can('faq.delete') ?? false);
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
