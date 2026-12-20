<?php

namespace App\Filament\Resources\Faqs\Schemas;

use App\Models\Faq;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class FaqForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'md' => 3])->schema([
                    Group::make()->schema([
                        Section::make('Nội dung FAQ')->schema([
                            Textarea::make('question')
                                ->label('Câu hỏi')
                                ->rows(2)
                                ->required()
                                ->columnSpanFull(),
                            Textarea::make('answer')
                                ->label('Câu trả lời')
                                ->rows(4)
                                ->required()
                                ->columnSpanFull(),
                            Placeholder::make('status_display')
                                ->label('Trạng thái')
                                ->content(function (?Faq $record): string {
                                    if (! $record) {
                                        return 'draft (FAQ mới luôn ở bản nháp; không chọn published trên form)';
                                    }

                                    return (string) ($record->status ?: 'draft');
                                })
                                ->helperText('Trạng thái chỉ đọc. Xuất bản qua hành động Duyệt & xuất bản, không chọn published tùy ý.'),
                            Placeholder::make('version_display')
                                ->label('Phiên bản')
                                ->content(fn (?Faq $record): string => (string) ($record?->version ?? 1)),
                            Placeholder::make('relation_context')
                                ->label('Ngữ cảnh gắn (pivot)')
                                ->content(function (?Faq $record): string {
                                    if (! $record) {
                                        return 'FAQ mới chưa gắn entity. Gắn qua relation manager trên sản phẩm/bài viết — không nhân bản nội dung theo từng SP.';
                                    }
                                    $record->loadCount(['products', 'posts', 'brands', 'productCategories', 'postCategories', 'caseStudies']);
                                    $parts = [];
                                    foreach ([
                                        'products_count' => 'sản phẩm',
                                        'posts_count' => 'bài viết',
                                        'brands_count' => 'thương hiệu',
                                        'product_categories_count' => 'danh mục SP',
                                        'post_categories_count' => 'danh mục bài',
                                        'case_studies_count' => 'dự án',
                                    ] as $key => $label) {
                                        $n = (int) ($record->{$key} ?? 0);
                                        if ($n > 0) {
                                            $parts[] = $n.' '.$label;
                                        }
                                    }

                                    return $parts === [] ? 'Chưa gắn pivot' : implode(', ', $parts);
                                }),
                        ]),
                        Section::make('Bằng chứng (evidence)')->schema([
                            Toggle::make('evidence.verified')
                                ->label('Nguồn đã xác minh')
                                ->helperText('Chỉ ghi nhận evidence.verified. Bật toggle này không xuất bản FAQ và không duyệt sự kiện AI.'),
                            Repeater::make('evidence.sources')
                                ->label('Nguồn')
                                ->schema([
                                    TextInput::make('label')->label('Nhãn')->maxLength(200),
                                    TextInput::make('url')->label('URL / tham chiếu')->maxLength(500),
                                ])
                                ->default([])
                                ->addActionLabel('Thêm nguồn')
                                ->helperText('Cần ít nhất một nguồn và verified=true trước khi xuất bản. Không tick tự duyệt fact AI.'),
                        ]),
                        Section::make('Provenance')->schema([
                            Textarea::make('provenance_json')
                                ->label('Provenance (JSON)')
                                ->rows(4)
                                ->dehydrated(false)
                                ->afterStateHydrated(function (Textarea $component, ?Faq $record): void {
                                    $value = $record?->provenance;
                                    $component->state(is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '');
                                })
                                ->helperText('Metadata nguồn gốc (job_id, v.v.). Không dùng để tự xuất bản.'),
                        ]),
                    ])->columnSpan(['default' => 1, 'md' => 2]),

                    Group::make()->schema([
                        Section::make('Phân loại & biên tập')->schema([
                            TextInput::make('group')
                                ->label('Nhóm (Group)'),
                            Select::make('source_type')
                                ->label('Nguồn')
                                ->options([
                                    'editorial' => 'Biên tập',
                                    'imported' => 'Nhập liệu',
                                    'ai' => 'AI (ứng viên)',
                                ])
                                ->default('editorial'),
                            Select::make('topics')
                                ->label('Chủ đề')
                                ->relationship('topics', 'name')
                                ->multiple()
                                ->preload()
                                ->searchable(),
                            Toggle::make('is_global')
                                ->label('FAQ toàn cục'),
                            Toggle::make('is_featured')
                                ->label('Nổi bật'),
                            TextInput::make('editorial_priority')
                                ->label('Ưu tiên biên tập')
                                ->numeric()
                                ->default(0),
                            Toggle::make('is_active')
                                ->label('Kích hoạt (cờ hiển thị)')
                                ->helperText('Không thay thế trạng thái published. FAQ công khai cần status=published và review.'),
                            TextInput::make('sort_order')
                                ->label('Thứ tự sắp xếp')
                                ->required()
                                ->numeric()
                                ->default(0),
                        ]),
                    ])->columnSpan(['default' => 1, 'md' => 1]),
                ]),
            ]);
    }
}
