<?php

namespace App\Filament\Pages;

use App\Services\Dealer\DealerOnboardingSettings;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final class DealerOnboardingSettingsPage extends Page
{
    protected string $view = 'filament.pages.dealer-onboarding-settings';

    /** @var array<string, mixed> */
    public array $form = [];

    public string $paletteText = '';

    public static function getNavigationGroup(): ?string
    {
        return 'Đại lý';
    }

    public static function getNavigationLabel(): string
    {
        return 'Cài đặt onboarding đại lý';
    }

    public function getTitle(): string
    {
        return 'Cài đặt onboarding đại lý';
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('settings.view');
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->fillFromSettings();
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->can('settings.edit'), 403);
        try {
            app(DealerOnboardingSettings::class)->save($this->payload());
        } catch (AuthorizationException $e) {
            abort(403);
        } catch (ValidationException $e) {
            throw $e;
        }
        Notification::make()->success()->title('Đã lưu cài đặt onboarding')->send();
        $this->fillFromSettings();
    }

    /** @return array<string, array{configured:mixed,effective:mixed,source:string,label:string}> */
    public function rows(): array
    {
        $settings = app(DealerOnboardingSettings::class);
        $out = [];
        foreach (array_keys(DealerOnboardingSettings::DEFAULTS) as $key) {
            $row = $settings->describe($key);
            $out[$key] = $row + ['label' => $this->labels()[$key] ?? $key];
        }

        return $out;
    }

    /** @return array<string, string> */
    public function promptOptions(): array
    {
        $templates = config('ai-dealer.prompt_templates', []);
        $profiles = config('ai-dealer.prompt_profiles', []);
        $out = [];
        foreach ($templates as $key => $label) {
            $out[$key] = (string) (data_get($profiles, $key.'.label') ?: $label);
        }

        return $out;
    }

    /** @return array<string, string> */
    public function toneOptions(): array
    {
        return config('ai-dealer.tones', []);
    }

    /** @return array<string, string> */
    public function lengthOptions(): array
    {
        $out = [];
        foreach (config('ai-dealer.lengths', []) as $key => $meta) {
            $out[$key] = is_array($meta) ? (string) ($meta['label'] ?? $key) : (string) $meta;
        }

        return $out;
    }

    /** @return array<string, string> */
    public function labels(): array
    {
        return [
            'code_prefix' => 'Tiền tố mã đại lý',
            'code_length' => 'Độ dài mã',
            'auto_generate_code' => 'Tự tạo mã',
            'manual_code_override' => 'Cho phép sửa mã thủ công',
            'auto_generate_slug' => 'Tự tạo slug',
            'logo_default_mode' => 'Chế độ logo mặc định',
            'logo_initials_rule' => 'Quy tắc chữ cái logo',
            'logo_background' => 'Màu nền logo',
            'logo_foreground' => 'Màu chữ logo',
            'logo_size' => 'Kích thước logo (px)',
            'logo_radius' => 'Bo góc logo (px)',
            'logo_palette' => 'Bảng màu logo (mỗi dòng một mã #RRGGBB)',
            'default_logo' => 'Logo mặc định dự án (đường dẫn media tương đối)',
            'cover_collection' => 'Bộ sưu tập ảnh bìa',
            'random_cover_enabled' => 'Chọn ảnh bìa ngẫu nhiên khi tạo',
            'default_cover' => 'Ảnh bìa mặc định (đường dẫn media tương đối)',
            'ai_default_prompt' => 'Mẫu prompt AI',
            'ai_default_tone' => 'Giọng AI',
            'ai_default_length' => 'Độ dài nội dung AI',
            'ai_generate_seo_enabled' => 'Cho phép AI tạo SEO',
            'ai_draft_review_required' => 'Bắt buộc duyệt bản nháp AI',
        ];
    }

    public function fillFromSettings(): void
    {
        $all = app(DealerOnboardingSettings::class)->all();
        $this->form = $all;
        $palette = $all['logo_palette'] ?? [];
        $this->paletteText = is_array($palette) ? implode("\n", $palette) : (string) $palette;
        foreach (['auto_generate_code', 'manual_code_override', 'auto_generate_slug', 'random_cover_enabled', 'ai_generate_seo_enabled', 'ai_draft_review_required'] as $bool) {
            $this->form[$bool] = (bool) ($all[$bool] ?? false);
        }
        $this->form['default_logo'] = $all['default_logo'] ?? '';
        $this->form['default_cover'] = $all['default_cover'] ?? '';
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $data = $this->form;
        $data['logo_palette'] = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $this->paletteText) ?: []), static fn (string $v): bool => $v !== ''));
        $data['code_length'] = (int) ($data['code_length'] ?? 6);
        $data['logo_size'] = (int) ($data['logo_size'] ?? 256);
        $data['logo_radius'] = (int) ($data['logo_radius'] ?? 32);
        foreach (['auto_generate_code', 'manual_code_override', 'auto_generate_slug', 'random_cover_enabled', 'ai_generate_seo_enabled', 'ai_draft_review_required'] as $bool) {
            $data[$bool] = filter_var($data[$bool] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        foreach (['default_logo', 'default_cover'] as $nullable) {
            $data[$nullable] = filled($data[$nullable] ?? null) ? (string) $data[$nullable] : null;
        }

        return $data;
    }
}
