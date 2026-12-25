<?php

namespace App\Filament\Pages;

use App\Models\Faq;
use App\Models\FaqTopic;
use App\Services\Faq\FaqSettings;
use App\Services\Settings\SettingService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FaqControlCenter extends Page
{
    protected string $view = 'filament.pages.faq-control-center';

    protected static ?string $slug = 'faq-control-center';

    protected static ?int $navigationSort = 5;

    public string $section = 'overview';

    public string $settingsModule = 'global';

    public array $settingsForm = [];

    public string $topicName = '';

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-chart-bar';
    }

    public static function getNavigationLabel(): string
    {
        return 'FAQ Control Center';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Nội dung';
    }

    public function getTitle(): string
    {
        return 'FAQ Control Center';
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('faq.view');
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->loadSettingsForm();
    }

    public function updatedSettingsModule(): void
    {
        $this->loadSettingsForm();
    }

    public function updatedSection(): void
    {
        if ($this->section === 'settings') {
            $this->loadSettingsForm();
        }
    }

    public function setSection(string $section): void
    {
        $allowed = ['overview', 'topics', 'analytics', 'zero-result', 'candidates', 'duplicates', 'feedback', 'settings'];
        abort_unless(in_array($section, $allowed, true), 404);
        $this->section = $section;
        $this->updatedSection();
    }

    public function overviewCounts(): array
    {
        return [
            'total' => Faq::query()->count(),
            'draft' => Faq::query()->where('status', 'draft')->count(),
            'needs_review' => Faq::query()->where('status', 'needs_review')->count(),
            'approved' => Faq::query()->where('status', 'approved')->count(),
            'published' => Faq::query()->where('status', 'published')->count(),
            'ai' => Faq::query()->where('source_type', 'ai')->count(),
            'global' => Faq::query()->where('is_global', true)->count(),
            'featured' => Faq::query()->where('is_featured', true)->count(),
        ];
    }

    public function topics()
    {
        return FaqTopic::query()->withCount('faqs')->orderBy('name')->limit(200)->get();
    }

    public function createTopic(): void
    {
        abort_unless((bool) auth()->user()?->can('faq.create'), 403);
        $name = trim($this->topicName);
        if ($name === '') {
            throw ValidationException::withMessages(['topicName' => 'Tên chủ đề bắt buộc.']);
        }
        $slug = Str::slug($name);
        FaqTopic::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
        $this->topicName = '';
        Notification::make()->success()->title('Đã lưu chủ đề')->send();
    }

    public function analyticsRows(): array
    {
        if (! Schema::hasTable('faq_search_queries')) {
            return [];
        }

        return DB::table('faq_search_queries')
            ->select('normalized_query', DB::raw('SUM(searches) as searches'), DB::raw('SUM(zero_results) as zero_results'))
            ->groupBy('normalized_query')
            ->orderByDesc('searches')
            ->limit(50)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    public function zeroResultRows(): array
    {
        if (! Schema::hasTable('faq_search_queries')) {
            return [];
        }

        return DB::table('faq_search_queries')
            ->select('normalized_query', 'day', 'searches', 'zero_results')
            ->where('zero_results', '>', 0)
            ->orderByDesc('day')
            ->limit(50)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    public function candidates()
    {
        return Faq::query()
            ->where('source_type', 'ai')
            ->whereIn('status', ['draft', 'needs_review', 'approved'])
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'question', 'status', 'source_type', 'version', 'created_at']);
    }

    public function duplicates(): array
    {
        return Faq::query()
            ->select('content_fingerprint', DB::raw('COUNT(*) as total'))
            ->whereNotNull('content_fingerprint')
            ->groupBy('content_fingerprint')
            ->having('total', '>', 1)
            ->orderByDesc('total')
            ->limit(50)
            ->get()
            ->map(function ($row) {
                $faqs = Faq::query()
                    ->where('content_fingerprint', $row->content_fingerprint)
                    ->orderBy('id')
                    ->limit(20)
                    ->get(['id', 'question', 'status']);

                return [
                    'fingerprint' => $row->content_fingerprint,
                    'total' => (int) $row->total,
                    'ids' => $faqs->pluck('id')->implode(', '),
                    'questions' => $faqs->pluck('question')->implode(' | '),
                ];
            })
            ->all();
    }

    public function feedbackRows(): array
    {
        if (! Schema::hasTable('faq_feedback')) {
            return [];
        }

        return DB::table('faq_feedback')
            ->join('faqs', 'faqs.id', '=', 'faq_feedback.faq_id')
            ->select('faq_feedback.id', 'faqs.question', 'faq_feedback.helpful', 'faq_feedback.reason', 'faq_feedback.day')
            ->orderByDesc('faq_feedback.id')
            ->limit(50)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    public function settingsExplain(): array
    {
        return app(FaqSettings::class)->explain($this->settingsModule);
    }

    public function saveSettings(): void
    {
        abort_unless((bool) auth()->user()?->can('settings.edit'), 403);
        $this->validateSettingsModule();
        $defaults = FaqSettings::DEFAULTS;
        $payload = [];
        foreach ($defaults as $key => $default) {
            if (! array_key_exists($key, $this->settingsForm)) {
                continue;
            }
            $value = $this->settingsForm[$key];
            if (is_bool($default)) {
                $payload[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_int($default)) {
                $payload[$key] = (int) $value;
            } else {
                $payload[$key] = (string) $value;
            }
        }
        $payload['search_driver'] = 'database';
        $payload['typo_tolerance'] = false;
        $payload['semantic_qa'] = false;
        $payload['semantic_dedup'] = false;
        $payload['ai_generation'] = false;

        $key = $this->settingsModule === 'global' ? 'faq.global' : 'faq.'.$this->settingsModule;
        app(SettingService::class)->set($key, $payload);
        $this->loadSettingsForm();
        Notification::make()->success()->title('Đã lưu cấu hình FAQ (các khóa được hỗ trợ)')->send();
    }

    private function validateSettingsModule(): void
    {
        if (! in_array($this->settingsModule, ['global', 'product', 'blog', 'category', 'brand', 'home', 'landing', 'price', 'calculator'], true)) {
            throw ValidationException::withMessages(['settingsModule' => 'Module FAQ không hợp lệ.']);
        }
    }

    private function loadSettingsForm(): void
    {
        $this->validateSettingsModule();
        $explain = app(FaqSettings::class)->explain($this->settingsModule);
        $this->settingsForm = [];
        foreach ($explain as $key => $row) {
            $this->settingsForm[$key] = $row['configured'];
        }
        $this->settingsForm['search_driver'] = 'database';
    }
}
