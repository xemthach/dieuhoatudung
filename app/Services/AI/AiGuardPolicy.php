<?php

namespace App\Services\AI;

use App\Models\User;
use App\Services\AI\Governance\ClaimClassifier;
use App\Services\Settings\SettingService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Single source of truth for Product-AI guard effects.
 * Locked guards never honour a persisted WARN/IGNORE value.
 */
final class AiGuardPolicy
{
    public const BLOCK = 'BLOCK';

    public const WARN = 'WARN';

    public const IGNORE = 'IGNORE';

    private const LOCKED_PREFIXES = [
        'AUTHORIZATION', 'PERMISSION', 'STALE_', 'DUPLICATE_',
        'ACTIVE_DRAFT_OR_APPLY_CONFLICT', 'APPLY_', 'FACT_CHECK_BLOCKED',
        'CONTRADICTED_', 'AMBIGUOUS_', 'UNSAFE_', 'FORBIDDEN_',
        'PARSER_', 'INVALID_', 'CROSS_PRODUCT_',
    ];

    private const EDITORIAL_OUTPUTS = [
        'CONTENT_TOO_SHORT' => 'content', 'MISSING_H2_H3' => 'content', 'MISSING_SEO' => 'seo',
        'MISSING_MERCHANT' => 'merchant', 'MISSING_FAQ' => 'faq',
    ];

    public function __construct(private readonly SettingService $settings)
    {
        // A worker booted before this config file was added can load the new
        // service with an old config repository. Load the same shipped registry,
        // never substitute permissive rules or discard persisted policies.
        if (config('ai_fact_policies') === null) {
            config(['ai_fact_policies' => require config_path('ai_fact_policies.php')]);
        }
    }

    public const FACT_MODES = ['OFF', 'WARN', 'AUTO_REWRITE', 'REVIEW_REQUIRED', 'BLOCK'];

    public function factSnapshot(): array
    {
        // Workers may use process-local cache stores; read committed settings for
        // every new snapshot while an in-flight job retains its own snapshot.
        $raw = $this->settings->get('ai_fact_check.policies', fresh: true);
        $document = is_array($raw) ? $raw : [];

        return ['document' => $document, 'invalid' => $raw !== null && ! is_array($raw),
            'version' => 'fact-v1:'.hash('sha256', json_encode($this->canonical(['settings' => $document, 'definitions' => config('ai_fact_policies')]), JSON_THROW_ON_ERROR))];
    }

    private function canonical(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonical($item);
            }
        }
        unset($item);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    public function fact(string $rule, string $module, ?array $snapshot = null): array
    {
        $definition = config('ai_fact_policies.rules.'.$rule);
        if (! is_array($definition) || ($module !== 'global' && ! array_key_exists($module, (array) config('ai_fact_policies.modules')))) {
            throw new \InvalidArgumentException("Unknown fact rule/module: {$rule}/{$module}. Reload config and restart the worker after upgrading the policy registry.");
        }
        $snapshot ??= $this->factSnapshot();
        $document = $snapshot['document'];
        $mandatory = (bool) ($definition['mandatory'] ?? false);
        $entry = $document['modules'][$module][$rule] ?? $document['global'][$rule] ?? null;
        $source = isset($document['modules'][$module][$rule]) ? 'MODULE' : (isset($document['global'][$rule]) ? 'GLOBAL' : 'DEFAULT');
        $mode = is_array($entry) ? ($entry['mode'] ?? null) : null;
        $valid = in_array($mode, self::FACT_MODES, true);
        $default = $module === 'global' ? $definition['default'] : config('ai_fact_policies.module_defaults.'.$module.'.'.$rule, $definition['default']);
        if ($source === 'DEFAULT' && $default !== $definition['default']) {
            $source = 'MODULE_DEFAULT';
        }

        return ['rule' => $rule, 'module' => $module, 'mode' => $mandatory ? 'BLOCK' : ($valid ? $mode : $default),
            'source' => $mandatory ? 'SYSTEM' : ((! $valid && ($entry !== null || $snapshot['invalid'])) ? 'INVALID_CONFIG_FALLBACK' : $source),
            'configured' => ! $mandatory && $valid, 'mandatory' => $mandatory,
            'fallback' => is_array($entry) && in_array($entry['fallback'] ?? null, ['WARN', 'REVIEW_REQUIRED', 'BLOCK'], true) ? $entry['fallback'] : 'REVIEW_REQUIRED',
            'version' => $snapshot['version']];
    }

    public function saveFact(string $scope, string $rule, string $mode, string $fallback, string $reason, string $expectedVersion, User $actor): void
    {
        $this->saveFacts($scope, [$rule => compact('mode', 'fallback')], $reason, $expectedVersion, $actor);
    }

    public function saveFacts(string $scope, array $changes, string $reason, string $expectedVersion, User $actor): void
    {
        abort_unless($actor->is_active && $actor->isSuperAdmin(), 403);
        Validator::make(compact('scope', 'changes', 'reason'), [
            'scope' => ['required', Rule::in(['global', ...array_keys(config('ai_fact_policies.modules'))])],
            'changes' => ['required', 'array', 'min:1'],
            'changes.*.mode' => ['required', Rule::in([...self::FACT_MODES, 'INHERIT'])],
            'changes.*.fallback' => ['required', 'in:WARN,REVIEW_REQUIRED,BLOCK'], 'reason' => ['required', 'string', 'max:2000'],
        ])->validate();
        foreach ($changes as $rule => $change) {
            if (! array_key_exists($rule, config('ai_fact_policies.rules')) || config('ai_fact_policies.rules.'.$rule.'.mandatory', false)) {
                throw new \InvalidArgumentException('Unknown or mandatory rule cannot be changed.');
            }
        }
        if (trim($reason) === '') throw new \InvalidArgumentException('Reason required.');
        $lock = Cache::lock('ai-fact-policy-change', 15);
        if (! $lock->get()) {
            throw new \RuntimeException('Policy change in progress. Reload and retry.');
        }
        try {
            DB::transaction(function () use ($scope, $changes, $reason, $expectedVersion, $actor) {
                // The unique settings row serializes writers even when PHP
                // processes use different local cache stores.
                DB::table('site_settings')->upsert([
                    'group' => 'ai_fact_check', 'key' => 'policies', 'type' => 'json', 'value' => '[]',
                    'created_at' => now(), 'updated_at' => now(),
                ], ['group', 'key'], ['key']);
                $snapshot = $this->factSnapshot();
                if (! hash_equals($snapshot['version'], $expectedVersion)) {
                    throw new \RuntimeException('Policy changed by another operator. Reload before saving.');
                }
                $document = $snapshot['document'];
                $events = [];
                foreach ($changes as $rule => $change) {
                    $path = $scope === 'global' ? 'global.'.$rule : 'modules.'.$scope.'.'.$rule;
                    $old = data_get($document, $path);
                    $new = $change['mode'] === 'INHERIT' ? null : ['mode' => $change['mode'], 'fallback' => $change['fallback']];
                    if ($old === $new) continue;
                    if ($new === null) Arr::forget($document, $path);
                    else Arr::set($document, $path, $new);
                    $events[$rule] = compact('old', 'new');
                }
                if ($events === []) return;
                $this->settings->set('ai_fact_check.policies', $document);
                $after = $this->factSnapshot();
                if ($after['document'] != $document) throw new \RuntimeException('Không xác minh được giá trị policy vừa lưu.');
                foreach ($events as $rule => $event) app(AITechnicalLogger::class)->event('ai_fact_policy', 'policy_changed', 'Fact-check policy updated.', [
                    'actor_id' => $actor->id, 'scope' => $scope, 'rule' => $rule, 'old' => $event['old'], 'new' => $event['new'],
                    'reason' => trim($reason), 'before_version' => $snapshot['version'], 'after_version' => $after['version'],
                ]);
            });
        } finally {
            $lock->release();
        }
    }

    public function ruleForIssue(string $issue, string $text = ''): ?string
    {
        [$prefix, $detail] = array_pad(explode(':', strtolower($issue), 2), 2, '');
        if (in_array($prefix, ['business_claim_needs_rewrite', 'claim_requires_rewrite', 'blocked_claim'], true)) {
            $prefix = $detail;
        }
        if ($prefix === 'bao_hanh') {
            return 'warranty';
        }
        if ($prefix === 'unverified_formula_claim') {
            $sentence = app(ClaimClassifier::class)->extractSentenceContext($text, explode(':', $issue, 2)[1] ?? '');

            return preg_match('/btu\s*\/\s*m[2²]/iu', $sentence) ? 'btu_per_m2' : 'specific_btu_result';
        }
        if (str_starts_with($prefix, 'unverified_price')) {
            return 'price';
        }
        if (str_contains($prefix, 'capacity') && ! str_contains($prefix, 'marketing')) {
            return 'verified_product_capacity';
        }
        if (in_array($prefix, ['unverified_technical_claim', 'contradicted_technical_claim'], true)) {
            return 'verified_product_specifications';
        }

        return array_key_exists($prefix, config('ai_fact_policies.rules')) ? $prefix : null;
    }

    /** Resolve existing detector findings; unknown/security findings retain their original disposition. */
    public function applyFacts(array $audit, string $text, string $module, ?array $snapshot = null): array
    {
        $snapshot ??= $this->factSnapshot();
        $warnings = [];
        $blocked = [];
        $decisions = [];
        foreach (['warnings', 'blocked_claims'] as $kind) {
            foreach ($audit[$kind] ?? [] as $issue) {
                $rule = $this->ruleForIssue($issue, $text);
                if (! $rule) {
                    if ($kind === 'warnings') {
                        $warnings[] = $issue;
                    } else {
                        $blocked[] = $issue;
                    }

continue;
                }
                $decision = $this->fact($rule, $module, $snapshot);
                $effect = $decision['mandatory'] ? ($kind === 'warnings' ? 'WARN' : 'BLOCK') : $decision['mode'];
                $claim = explode(':', $issue, 2)[1] ?? $issue;
                $evidence = collect($audit['technical_claims'] ?? [])->first(fn ($item) => ($item['original'] ?? null) === $claim);
                $decisions[] = $decision + ['issue' => $issue, 'claim' => $claim, 'disposition' => $effect,
                    'evidence_source' => $evidence['source'] ?? 'No matching verified evidence from detector',
                    'verified_value' => $evidence['verified_value'] ?? null,
                    'resolution' => $effect === 'AUTO_REWRITE' ? 'Omit unsupported claim and revalidate' : 'Review claim and source evidence'];
                if ($effect === 'BLOCK') {
                    $blocked[] = $issue;
                } elseif ($effect !== 'OFF') {
                    $warnings[] = $decision['configured'] ? 'fact_policy_'.strtolower($effect).':'.$rule.':'.$issue : $issue;
                }
            }
        }
        $audit['warnings'] = array_values(array_unique($warnings));
        $audit['blocked_claims'] = array_values(array_unique($blocked));
        $audit['policy_decisions'] = $decisions;
        $audit['policy_version'] = $snapshot['version'];
        $audit['policy_snapshot'] = $snapshot;
        if (collect($decisions)->contains('configured', true)) {
            $audit['status'] = $blocked ? 'blocked' : ($warnings ? 'completed_with_warnings' : 'verified');
        }

        return $audit;
    }

    /** @return array{code:string,effect:string,overrideable:bool,source:string} */
    public function evaluate(string $code): array
    {
        $code = strtoupper(trim(explode(':', $code, 2)[0]));
        if ($this->locked($code)) {
            return compact('code') + ['effect' => self::BLOCK, 'overrideable' => false, 'source' => 'SYSTEM'];
        }

        $default = self::WARN;
        $raw = $this->settings->get('ai_guard_policy.'.$code);
        $configured = $raw === null ? null : strtoupper(trim((string) $raw));
        $valid = in_array($configured, [self::BLOCK, self::WARN, self::IGNORE], true);
        $effect = $valid ? $configured : $default;
        $source = $raw === null ? 'DEFAULT' : ($valid ? 'ADMIN_CONFIG' : 'INVALID_CONFIG_FALLBACK');

        return compact('code', 'effect', 'source') + ['overrideable' => true];
    }

    /** @return array<string,string> */
    public function snapshot(): array
    {
        return collect(array_keys(self::EDITORIAL_OUTPUTS))
            ->mapWithKeys(fn (string $code): array => [$code => $this->evaluate($code)['effect']])
            ->all();
    }

    public function version(?array $snapshot = null): string
    {
        return 'ai-guard-policy-v1:'.substr(hash('sha256', json_encode($snapshot ?? $this->snapshot(), JSON_UNESCAPED_SLASHES)), 0, 12);
    }

    public function locked(string $code): bool
    {
        foreach (self::LOCKED_PREFIXES as $prefix) {
            if ($code === $prefix || str_starts_with($code, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function editorialOutput(string $issue): ?string
    {
        return self::EDITORIAL_OUTPUTS[strtoupper(trim(explode(':', $issue, 2)[0]))] ?? null;
    }
}
