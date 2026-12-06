<?php

namespace App\Filament\Resources\Shared\Forms;

use App\Models\AiProvider;
use App\Models\MediaFile;
use App\Models\Product;
use App\Services\AI\ContentTask;
use App\Services\AI\ProviderCapabilities;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

final class ContentStudioFields
{
    public static function make(bool $action = false): Section
    {
        return Section::make('Content Studio')->description('Dàn ý, nội dung theo sản phẩm và vị trí ảnh được lưu cùng bản nháp.')
            ->schema([
                Toggle::make('studio_enabled')->label('Lập dàn ý và sử dụng ảnh')->live()->dehydrated($action),
                Select::make('studio_type')->label('Loại bài')->options(ContentTask::labels('types'))->default('blog')->afterStateHydrated(fn ($component, $state) => $component->state($state ?? 'blog'))->dehydrated($action),
                Select::make('studio_operation')->label('Thao tác')->options(ContentTask::labels('operations'))->default('write')->afterStateHydrated(fn ($component, $state) => $component->state($state ?? 'write'))->dehydrated($action),
                Select::make('studio_style')->label('Phong cách')->options(ContentTask::labels('styles'))->default('professional')->afterStateHydrated(fn ($component, $state) => $component->state($state ?? 'professional'))->dehydrated($action),
                TextInput::make('studio_words')->label('Số từ mục tiêu')->integer()->minValue(100)->maxValue(4000)->default(1000)->afterStateHydrated(fn ($component, $state) => $component->state($state ?? 1000))->dehydrated($action),
                TextInput::make('studio_audience')->label('Đối tượng đọc')->maxLength(500)->dehydrated($action),
                TextInput::make('studio_primary_keyword')->label('Từ khóa chính của Studio')->maxLength(255)->dehydrated($action),
                Select::make('studio_products')->label('Product trong bài')->multiple()->searchable()
                    ->options(fn () => Product::query()->orderBy('model_code')->get(['id', 'model_code', 'name'])
                        ->mapWithKeys(fn ($product) => [$product->id => $product->model_code ?: ($product->name ?: 'Product #'.$product->id)])->all())->dehydrated($action),
                Select::make('studio_routing_mode')->label('Chọn model AI')->options(['auto' => 'Tự động theo capability', 'preferred' => 'Ưu tiên model', 'manual' => 'Chỉ model đã chọn'])->default('auto')->afterStateHydrated(fn ($component, $state) => $component->state($state ?? 'auto'))->dehydrated($action),
                Select::make('studio_provider_id')->label('Provider/model văn bản')
                    ->options(fn () => AiProvider::query()->where('status', 'active')->get()->mapWithKeys(fn ($p) => [$p->id => $p->name.' / '.$p->model])->all())->dehydrated($action),
                Select::make('studio_image_mode')->label('Ảnh trong bài')->options(['none' => 'Không chèn ảnh', 'auto' => 'Chọn ảnh đã xác minh', 'library' => 'Chọn từ thư viện', 'illustration' => 'Ảnh minh họa AI khi có provider'])->default('none')->afterStateHydrated(fn ($component, $state) => $component->state($state ?? 'none'))->dehydrated($action),
                Select::make('studio_image_provider_id')->label('Provider/model ảnh')
                    ->options(fn () => AiProvider::where('status', 'active')->get()->filter(fn ($p) => app(ProviderCapabilities::class)->supports($p, ['image_generation']))->mapWithKeys(fn ($p) => [$p->id => $p->name.' / '.$p->model])->all())->dehydrated($action),
                Select::make('studio_media_ids')->label('Ảnh thư viện')->multiple()->searchable()
                    ->options(fn () => MediaFile::whereNotNull('content_evidence_json')->get(['id', 'path', 'original_name'])
                        ->mapWithKeys(fn ($media) => [$media->id => $media->original_name ?: $media->path])->all())->dehydrated($action),
                TextInput::make('studio_image_count')->label('Số ảnh tối đa')->integer()->minValue(0)->maxValue(4)->default(2)->afterStateHydrated(fn ($component, $state) => $component->state($state ?? 2))->dehydrated($action),
                Textarea::make('studio_instruction')->label('Yêu cầu biên tập')->maxLength(4000)->dehydrated($action),
                Textarea::make('studio_source_notes')->label('Tài liệu/ngữ cảnh người dùng')->helperText('Thông số kỹ thuật tiếp tục được đối chiếu với dữ kiện đã xác minh.')->maxLength(16000)->dehydrated($action),
                TextInput::make('studio_max_cost_usd')->label('Ngân sách tối đa (USD)')->numeric()->minValue(0)
                    ->helperText('Khi đặt ngân sách, provider cần được cấu hình giá để tính trần chi phí.')->dehydrated($action),
            ])->columns(2)->collapsible()->collapsed();
    }

    public static function task(array $state): ?array
    {
        if (! ($state['studio_enabled'] ?? false)) {
            return null;
        }
        $fields = ['type', 'operation', 'style', 'words', 'products', 'routing_mode', 'provider_id',
            'image_mode', 'image_provider_id', 'media_ids', 'image_count', 'instruction', 'source_notes', 'max_cost_usd', 'audience', 'primary_keyword'];
        $task = [];
        foreach ($fields as $key) {
            if (array_key_exists('studio_'.$key, $state) && $state['studio_'.$key] !== null) {
                $task[$key] = $state['studio_'.$key];
            }
        }

        return ContentTask::normalize($task);
    }
}
