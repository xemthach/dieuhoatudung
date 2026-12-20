<?php

namespace App\Filament\Resources\AiProviders\Schemas;

use App\Services\AI\ProviderCapabilities;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AiProviderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make([
                    'default' => 1,
                    'lg' => 4,
                ])->schema([

                    // ── Main Content (3/4) ──
                    Group::make([
                        Section::make('Cấu hình API')->schema([
                            Grid::make([
                                'default' => 1,
                                'md' => 2,
                            ])->schema([
                                Select::make('provider')
                                    ->label('Nhà cung cấp (Provider)')
                                    ->options([
                                        'gemini' => 'Google Gemini',
                                        'openai' => 'OpenAI',
                                        'claude' => 'Anthropic Claude',
                                        'groq' => 'Groq',
                                        'ollama' => 'Ollama (Local)',
                                        'custom' => 'Custom OpenAI-compatible',
                                    ])
                                    ->required()
                                    ->columnSpan(1),
                                TextInput::make('name')
                                    ->label('Tên gọi nhớ')
                                    ->required()
                                    ->columnSpan(1),
                                TextInput::make('model')
                                    ->label('Model (VD: gemini-2.5-flash)')
                                    ->required()
                                    ->columnSpanFull(),
                                TextInput::make('api_key')
                                    ->label('API Key')
                                    ->password()
                                    ->revealable()
                                    ->helperText('Khóa API sẽ được mã hóa khi lưu.')
                                    ->columnSpanFull(),
                                TextInput::make('endpoint')
                                    ->label('Endpoint (Dành cho Ollama/Custom)')
                                    ->helperText('Chỉ dùng cho Ollama hoặc endpoint tương thích OpenAI.')
                                    ->url()
                                    ->columnSpanFull(),
                            ]),
                        ]),

                        Section::make('Giới hạn sử dụng')->schema([
                            Grid::make([
                                'default' => 1,
                                'md' => 2,
                            ])->schema([
                                TextInput::make('minute_limit')
                                    ->label('Giới hạn / Phút (RPM)')
                                    ->numeric()
                                    ->columnSpan(1),
                                TextInput::make('daily_limit')
                                    ->label('Giới hạn / Ngày (RPD)')
                                    ->numeric()
                                    ->columnSpan(1),
                            ]),
                        ])->collapsed(),
                    ])->columnSpan([
                        'default' => 1,
                        'lg' => 3,
                    ]),

                    // ── Sidebar (1/4) ──
                    Group::make([
                        Section::make('Cài đặt luân phiên')->schema([
                            Select::make('priority')
                                ->label('Độ ưu tiên')
                                ->options([
                                    'primary' => 'Chính (Primary)',
                                    'fallback' => 'Dự phòng (Fallback)',
                                ])
                                ->default('primary')
                                ->required(),
                            TextInput::make('weight')
                                ->label('Trọng số (Weight)')
                                ->helperText('Chia tỷ lệ requests giữa các key cùng priority.')
                                ->required()
                                ->numeric()
                                ->minValue(1)
                                ->default(1),
                        ]),

                        Section::make('Trạng thái')->schema([
                            Select::make('status')
                                ->label('Trạng thái')
                                ->options([
                                    'active' => 'Hoạt động',
                                    'inactive' => 'Tắt',
                                    'rate_limited' => 'Rate Limited',
                                    'failed' => 'Lỗi (Failed)',
                                ])
                                ->default('active')
                                ->required(),
                            Toggle::make('is_default')
                                ->label('Là cấu hình mặc định'),
                        ]),

                        Section::make('Tính năng hỗ trợ')->schema([
                            Select::make('capabilities_json')->label('Capability đã xác nhận')->multiple()
                                ->options(ProviderCapabilities::LABELS)
                                ->afterStateHydrated(function ($component, $state, $record): void {
                                    if ($state === null) {
                                        $component->state(array_merge(['text', 'long_form', 'rewrite', 'seo'],
                                            $record?->supports_json_mode ? ['structured'] : []));
                                    }
                                })
                                ->helperText('Chỉ chọn capability của model/adapter đã kiểm tra. Vision, web research và chỉnh sửa ảnh sẽ báo chưa hỗ trợ ở adapter hiện tại.'),
                            TextInput::make('routing_config_json.context_tokens')->label('Context tối đa (token)')->integer()->minValue(1),
                            TextInput::make('routing_config_json.input_per_million')->label('USD / 1 triệu input token')->numeric()->minValue(0),
                            TextInput::make('routing_config_json.output_per_million')->label('USD / 1 triệu output token')->numeric()->minValue(0),
                            TextInput::make('routing_config_json.image_price_usd')->label('Trần USD / ảnh')->numeric()->minValue(0),
                            Select::make('routing_config_json.output_permission')->label('Quyền sử dụng ảnh đầu ra')
                                ->options(['owned' => 'Được phép sử dụng theo quyền sở hữu', 'licensed' => 'Được cấp phép sử dụng']),
                            TextInput::make('routing_config_json.output_rights_source')->label('Nguồn điều khoản/quyền sử dụng ảnh')->maxLength(2000),
                            Select::make('routing_config_json.image_size')->label('Kích thước ảnh đã báo giá')
                                ->options(['1024x1024' => '1024 × 1024', '1536x1024' => '1536 × 1024', '1024x1536' => '1024 × 1536']),
                            Select::make('routing_config_json.image_response_format')->label('Định dạng phản hồi ảnh')
                                ->options(['b64_json' => 'Yêu cầu b64_json', 'native' => 'Base64 mặc định của model'])
                                ->helperText('Dùng định dạng mà model thực tế hỗ trợ. Adapter chỉ nhận byte ảnh base64, không tự tải URL trả về.'),
                            Toggle::make('supports_json_mode')
                                ->label('Hỗ trợ JSON Mode')
                                ->default(false),
                            Toggle::make('supports_streaming')
                                ->label('Hỗ trợ Streaming')
                                ->default(false),
                        ]),
                    ])->columnSpan([
                        'default' => 1,
                        'lg' => 1,
                    ]),

                ]),
            ]);
    }
}
