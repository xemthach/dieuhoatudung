<?php

namespace App\Services\Faq;

use App\Services\Settings\SettingService;

class FaqSettings
{
    public const DEFAULTS = [
        'enabled' => false,
        'page_size' => 12,
        'initial_limit' => 6,
        'first_open' => false,
        'search_enabled' => true,
        'highlight_enabled' => true,
        'feedback_enabled' => true,
        'debounce_ms' => 300,
        'schema_enabled' => true,
        'zero_result_logging' => true,
        'ai_generation' => false,
        'semantic_qa' => false,
        'semantic_dedup' => false,
        'search_driver' => 'database',
        'typo_tolerance' => false,
        'sort' => 'relevance',
    ];

    public function __construct(private SettingService $settings) {}

    public function forModule(string $module = 'global'): array
    {
        return array_map(fn (array $row) => $row['effective'], $this->explain($module));
    }

    public function explain(string $module = 'global'): array
    {
        $global = $this->settings->get('faq.global', []);
        $local = $module === 'global' ? [] : $this->settings->get('faq.'.$module, []);
        $global = is_array($global) ? $global : [];
        $local = is_array($local) ? $local : [];
        $result = [];
        foreach (self::DEFAULTS as $key => $default) {
            $source = array_key_exists($key, $local) ? $module : (array_key_exists($key, $global) ? 'global' : 'default');
            $value = $local[$key] ?? $global[$key] ?? $default;
            $effective = $this->validate($key, $value, $default);
            $result[$key] = ['configured' => $value, 'effective' => $effective, 'source' => $effective === $value ? $source : $source.':validated-fallback'];
        }
        return $result;
    }

    private function validate(string $key, mixed $value, mixed $default): mixed
    {
        if (in_array($key, ['semantic_qa', 'semantic_dedup', 'ai_generation', 'typo_tolerance'], true)) {
            return false;
        }
        if ($key === 'search_driver') {
            return 'database';
        }
        if (is_bool($default)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        }
        if (is_int($default)) {
            $max = $key === 'debounce_ms' ? 2000 : ($key === 'initial_limit' ? 12 : 48);
            return is_numeric($value) ? max(1, min($max, (int) $value)) : $default;
        }
        $allowed = $key === 'search_driver' ? ['database', 'meilisearch', 'typesense'] : ['relevance', 'featured', 'newest', 'editorial'];
        return in_array($value, $allowed, true) ? $value : $default;
    }
}
