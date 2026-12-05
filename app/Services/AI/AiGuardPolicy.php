<?php

namespace App\Services\AI;

use App\Services\Settings\SettingService;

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

    public function __construct(private readonly SettingService $settings) {}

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
            if ($code === $prefix || str_starts_with($code, $prefix)) return true;
        }
        return false;
    }

    public function editorialOutput(string $issue): ?string
    {
        return self::EDITORIAL_OUTPUTS[strtoupper(trim(explode(':', $issue, 2)[0]))] ?? null;
    }
}
