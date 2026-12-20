<?php

namespace App\Filament\Pages;

use App\Models\ImportGovernanceAudit;
use App\Models\SiteSetting;
use App\Services\DataTransfer\ImportGovernanceService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;

class ImportGovernancePage extends Page
{
    protected string $view = 'filament.pages.import-governance';

    protected static ?string $slug = 'import-export-governance';

    protected static ?int $navigationSort = 2;

    public array $modes = [];

    public array $reasons = [];

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-shield-check';
    }

    public static function getNavigationLabel(): string
    {
        return 'Import / Export & Data Governance';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Hệ thống';
    }

    public function getTitle(): string
    {
        return 'Import / Export & Data Governance';
    }

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return (bool) ($u && ($u->isSuperAdmin() || $u->can('import_governance.view')));
    }

    public function mount(): void
    {
        $service = app(ImportGovernanceService::class);
        foreach (ImportGovernanceService::definitions() as $key => $definition) {
            $this->modes[$this->stateKey($key)] = $service->mode($key);
        }
    }

    public function policies(): array
    {
        $service = app(ImportGovernanceService::class);
        $latest = ImportGovernanceAudit::query()->with('operator')->latest('changed_at')->get()->unique('policy_key')->keyBy('policy_key');
        $saved = SiteSetting::query()->get(['group', 'key'])->mapWithKeys(fn (SiteSetting $setting): array => [
            $setting->group.'.'.$setting->key => true,
        ]);

        return collect(ImportGovernanceService::definitions())->map(function ($definition, $key) use ($service, $latest, $saved) {
            $audit = $latest->get($key);

            return $definition + [
                'key' => $key,
                'current' => $service->mode($key),
                'active' => ImportGovernanceService::isActive($key),
                'source' => ($definition['system_locked'] ?? false) ? 'Hệ thống' : ($saved->has($key) ? 'Site Settings' : 'Mặc định'),
                'last_changed_by' => $audit?->operator?->name,
                'last_changed_at' => $audit?->changed_at,
                'last_reason' => $audit?->reason,
            ];
        })->values()->all();
    }

    public function recentAudits()
    {
        return ImportGovernanceAudit::query()->with('operator')->latest('changed_at')->limit(20)->get();
    }

    public function savePolicy(string $key): void
    {
        $actor = auth()->user();
        abort_unless($actor && ($actor->isSuperAdmin() || $actor->can('import_governance.change')), 403);
        $definition = ImportGovernanceService::definitions()[$key] ?? null;
        abort_unless($definition, 422);
        abort_if($definition['system_locked'] ?? false, 403);
        abort_unless(ImportGovernanceService::isActive($key), 422, 'Chính sách này chưa có consumer nên không thể thay đổi từ giao diện.');
        $stateKey = $this->stateKey($key);
        $reasonField = 'reasons.'.$stateKey;
        $modeField = 'modes.'.$stateKey;
        if (is_string($this->reasons[$stateKey] ?? null)) {
            $this->reasons[$stateKey] = trim($this->reasons[$stateKey]);
        }
        $this->validate([
            $reasonField => ['required', 'string', 'max:2000'],
            $modeField => ['required', 'string', Rule::in($definition['modes'])],
        ], [
            $reasonField.'.required' => 'Vui lòng nhập lý do thay đổi chính sách trước khi lưu.',
            $reasonField.'.string' => 'Lý do thay đổi phải là văn bản.',
            $reasonField.'.max' => 'Lý do thay đổi không được vượt quá 2.000 ký tự.',
            $modeField.'.in' => 'Chế độ không hợp lệ cho chính sách này.',
        ]);
        app(ImportGovernanceService::class)->change($key, $this->modes[$stateKey], $this->reasons[$stateKey], $actor);
        $this->reasons[$stateKey] = '';
        $this->resetValidation([$reasonField, $modeField]);
        Notification::make()->success()->title('Đã cập nhật chính sách và ghi nhật ký')->send();
    }

    public function stateKey(string $key): string
    {
        return str_replace('.', '__', $key);
    }
}
