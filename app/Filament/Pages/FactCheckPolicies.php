<?php

namespace App\Filament\Pages;

use App\Models\AiTechnicalLog;
use App\Services\AI\AIContentGovernance;
use App\Services\AI\AiGuardPolicy;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

final class FactCheckPolicies extends Page
{
    protected string $view = 'filament.pages.fact-check-policies';

    public string $scope = 'global';

    public array $modes = [];

    public array $fallbacks = [];

    #[Locked]
    public array $savedModes = [];

    #[Locked]
    public array $savedFallbacks = [];

    public string $reason = '';

    #[Locked]
    public string $version = '';

    private ?array $policySnapshot = null;

    public array $fixtureResult = [];

    public string $saveResult = '';

    public string $search = '';
    public string $category = '';
    public string $filterMode = '';
    public string $filterSource = '';

    public string $sampleContent = 'Công thức là 600 BTU/m2. Cần khảo sát công trình.';

    public static function getNavigationGroup(): ?string
    {
        return 'AI';
    }

    public static function getNavigationLabel(): string
    {
        return 'Fact Check Policies';
    }

    public function getTitle(): string
    {
        return 'Chính sách kiểm tra nội dung AI';
    }

    public static function canAccess(): bool
    {
        return (bool) (auth()->user()?->is_active && auth()->user()?->isSuperAdmin());
    }

    public function mount(): void
    {
        $this->reloadPolicy();
    }

    public function updatedScope(): void
    {
        $this->reloadPolicy();
    }

    public function reloadPolicy(): void
    {
        abort_unless(self::canAccess(), 403);
        $snapshot = $this->policySnapshot = app(AiGuardPolicy::class)->factSnapshot();
        $this->version = $snapshot['version'];
        foreach (config('ai_fact_policies.rules') as $key => $rule) {
            $entry = $this->scope === 'global' ? ($snapshot['document']['global'][$key] ?? null) : ($snapshot['document']['modules'][$this->scope][$key] ?? null);
            $this->modes[$key] = $entry['mode'] ?? 'INHERIT';
            $this->fallbacks[$key] = $entry['fallback'] ?? 'REVIEW_REQUIRED';
        }
        $this->savedModes = $this->modes;
        $this->savedFallbacks = $this->fallbacks;
    }

    public function changes(): array
    {
        $changes = [];
        foreach (config('ai_fact_policies.rules') as $key => $rule) {
            if ($rule['mandatory'] ?? false) continue;
            $mode = $this->modes[$key] ?? 'INHERIT';
            $fallback = $this->fallbacks[$key] ?? 'REVIEW_REQUIRED';
            if ($mode !== ($this->savedModes[$key] ?? 'INHERIT')
                || ($mode === 'AUTO_REWRITE' && $fallback !== ($this->savedFallbacks[$key] ?? 'REVIEW_REQUIRED'))) {
                $changes[$key] = compact('mode', 'fallback');
            }
        }
        return $changes;
    }

    public function saveChanges(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->validate(['reason' => ['required', 'string', 'max:2000']]);
        $changes = $this->changes();
        if ($changes === []) {
            Notification::make()->warning()->title('Không có thay đổi để lưu')->send();
            return;
        }
        try {
            app(AiGuardPolicy::class)->saveFacts($this->scope, $changes, trim($this->reason), $this->version, auth()->user());
        } catch (\RuntimeException|\InvalidArgumentException $error) {
            $this->addError('reason', $error->getMessage());
            return;
        }
        $this->reason = '';
        $this->reloadPolicy();
        $this->saveResult = 'Đã lưu '.count($changes).' chính sách · '.now()->format('d/m/Y H:i:s').' · '.auth()->user()->name.' · '.substr($this->version, 0, 20);
        Notification::make()->success()->title('Đã lưu '.count($changes).' chính sách')
            ->body('Cấu hình đã được đọc lại. Phiên bản: '.substr($this->version, 0, 20))->send();
    }

    public function saveRule(string $rule): void
    {
        abort_unless(self::canAccess(), 403);
        $this->validate(['reason' => ['required', 'string', 'max:2000'], 'scope' => ['required', Rule::in(['global', ...array_keys(config('ai_fact_policies.modules'))])]]);
        try {
            app(AiGuardPolicy::class)->saveFact($this->scope, $rule, $this->modes[$rule] ?? '', $this->fallbacks[$rule] ?? '', trim($this->reason), $this->version, auth()->user());
        } catch (\RuntimeException|\InvalidArgumentException $error) {
            $this->addError('reason', $error->getMessage());

            return;
        }
        $this->reason = '';
        $this->reloadPolicy();
        $effective = $this->effective($rule);
        Notification::make()->success()->title('Đã lưu chính sách và audit')
            ->body("Hiệu lực {$effective['mode']} · {$effective['source']} · {$this->version}")->send();
    }

    public function effective(string $rule): array
    {
        $policy = app(AiGuardPolicy::class);
        $this->policySnapshot ??= $policy->factSnapshot();

        return $policy->fact($rule, $this->scope, $this->policySnapshot);
    }

    public function filteredRules(): array
    {
        return collect(config('ai_fact_policies.rules'))->filter(function (array $rule, string $key): bool {
            $effective = $this->effective($key);
            return ($this->search === '' || str_contains(mb_strtolower($key.' '.$rule['label']), mb_strtolower(trim($this->search))))
                && ($this->category === '' || $rule['category'] === $this->category)
                && ($this->filterMode === '' || $effective['mode'] === $this->filterMode)
                && ($this->filterSource === '' || ($this->filterSource === 'SYSTEM' ? $effective['mandatory'] : ! $effective['mandatory']));
        })->all();
    }

    public function audits()
    {
        return AiTechnicalLog::where('module', 'ai_fact_policy')->latest('id')->limit(20)->get();
    }

    public function decisions()
    {
        return AiTechnicalLog::where('module', 'ai_fact_decision')->latest('id')->limit(10)->get();
    }

    public function summary(): array
    {
        $rules = config('ai_fact_policies.rules');
        $effective = collect(array_keys($rules))->map(fn (string $key) => $this->effective($key));
        return [
            'total' => count($rules),
            'configurable' => collect($rules)->filter(fn ($rule) => ! ($rule['mandatory'] ?? false))->count(),
            'system' => collect($rules)->filter(fn ($rule) => (bool) ($rule['mandatory'] ?? false))->count(),
            'configured' => collect($this->savedModes)->filter(fn ($mode) => $mode !== 'INHERIT')->count(),
            'review' => $effective->where('mode', 'REVIEW_REQUIRED')->count(),
        ];
    }

    public function testPolicy(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->validate(['sampleContent' => ['required', 'string', 'max:5000']]);
        $payload = ['content' => '<p>'.e($this->sampleContent).'</p>'];
        $audit = app(AIContentGovernance::class)->validatePayload($payload,
            ['policy_module' => $this->scope === 'global' ? 'blog' : $this->scope, 'allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => []], ['content']);
        $this->fixtureResult = ['status' => $audit['status'], 'text' => strip_tags($payload['content']), 'warnings' => $audit['warnings'], 'blocked' => $audit['blocked_claims'],
            'decisions' => $audit['policy_decisions'] ?? [], 'version' => $audit['policy_version'] ?? null];
    }
}
