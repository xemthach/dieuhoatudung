<?php

namespace App\Services\AI;

use App\Models\AiContentJob;
use App\Models\Product;
use App\Services\AI\Governance\AICodeLeakDetector;
use App\Services\AI\Governance\BusinessClaimValidator;
use App\Services\AI\Governance\ContentSafetyValidator;
use App\Services\AI\Governance\ForbiddenClaimEngine;
use App\Services\AI\Governance\HVACTechnicalFactValidator;
use App\Services\AI\Governance\UTF8ContentValidator;
use App\Services\AI\Governance\VerifiedFactRegistry;
use App\Services\Calculator\BtuCalculatorService;
use App\Services\Product\ProductContentEligibilityPolicy;
use App\Services\Product\ProductTechnicalFactResolver;
use App\Support\IssueList;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class AIContentGovernance
{
    public const PROMPT_VERSION = 'ai-product-content-layer-v2';

    public function __construct(
        private readonly VerifiedFactRegistry $factRegistry,
        private readonly HVACTechnicalFactValidator $technicalFactValidator,
        private readonly BusinessClaimValidator $businessClaimValidator,
        private readonly ContentSafetyValidator $contentSafetyValidator,
        private readonly ForbiddenClaimEngine $claimEngine,
        private readonly AICodeLeakDetector $codeLeakDetector,
        private readonly UTF8ContentValidator $utf8Validator,
        private readonly ProductTechnicalFactResolver $technicalFacts,
    ) {}

    private const NUMERIC_UNITS = [
        'btu', 'kw', 'hp', 'm2', 'm²', 'db', 'pa', 'mm', 'kg', 'w', 'a', 'vnd',
    ];

    private const TECHNICAL_FIELDS = [
        'btu' => 'missing_btu',
        'capacity_kw' => 'missing_capacity_kw',
        'hp' => 'missing_hp',
        'power_consumption' => 'missing_power_consumption',
        'airflow' => 'missing_airflow',
        'noise_level' => 'missing_noise_level',
        'refrigerant_gas' => 'missing_refrigerant',
        'voltage' => 'missing_phase',
        'indoor_dimensions' => 'missing_indoor_dimensions',
        'outdoor_dimensions' => 'missing_outdoor_dimensions',
        'weight' => 'missing_weight',
        'recommended_area' => 'missing_recommended_area',
    ];

    private const FORBIDDEN_CLAIMS = [
        'tot_nhat' => ['pattern' => '/\btot nhat\b/u', 'source_key' => 'policy.best_claim'],
        're_nhat' => ['pattern' => '/\bre nhat\b/u', 'source_key' => 'policy.price_claim'],
        'tiet_kiem_nhat' => ['pattern' => '/\btiet kiem nhat\b/u', 'source_key' => 'policy.energy_claim'],
        'vuot_troi' => ['pattern' => '/\bvuot troi\b/u', 'source_key' => 'policy.performance_claim'],
        'chinh_hang' => ['pattern' => '/\bchinh hang\b/u', 'source_key' => 'policy.official_goods'],
        'bao_hanh' => ['pattern' => '/\bbao hanh\b/u', 'source_key' => 'product.warranty_info'],
        'mien_phi' => ['pattern' => '/\bmien phi\b/u', 'source_key' => 'policy.free_claim'],
        'co_cq' => ['pattern' => '/\b(co\/cq|co cq)\b/u', 'source_key' => 'policy.co_cq'],
        'vat' => ['pattern' => '/\bvat\b/u', 'source_key' => 'policy.vat'],
        'percent_100' => ['pattern' => '/100\s*%/u', 'source_key' => 'policy.percent_100'],
    ];

    private const INTERNAL_LANGUAGE_PATTERNS = [
        'internal_class_name' => '/\b[A-Z][a-z]+(?:[A-Z][A-Za-z0-9]+)+(?:Service|Controller|Model|Repository|Provider|Gateway|Adapter)?\b/u',
        'internal_layer_name' => '/\b[A-Za-z0-9_]*(?:Service|Controller|Model|Repository|Provider|Gateway|Adapter)\b/u',
        'internal_function_name' => '/\b[a-zA-Z_][a-zA-Z0-9_]*\s*\(\s*\)/u',
        'internal_variable_path' => '/\b(?:product|post|blog|config|request|response|job|payload|input|output)\.[a-zA-Z_][a-zA-Z0-9_.]*\b/iu',
        'raw_variable' => '/(?:\{\{|\}\}|\$[a-zA-Z_][a-zA-Z0-9_]*)/u',
    ];

    public function buildProductContext(Product $product, array $contentTask = []): array
    {
        $product->loadMissing(['brand', 'category', 'tags', 'faqs', 'relatedProducts', 'posts']);
        $hvac = app(\App\Services\Catalogue\HvacContentFacts::class)->context($product);
        $legacyTechnical = $hvac === [] || \App\Services\Catalogue\HvacProductView::supportsLegacyCapacity((object) $hvac['taxonomy']);

        $allowedFacts = [];
        $this->addFact($allowedFacts, 'product.id', $product->id, 'products.id');
        $this->addFact($allowedFacts, 'product.name', $product->name, 'products.name');
        $this->addFact($allowedFacts, 'product.slug', $product->slug, 'products.slug');
        $this->addFact($allowedFacts, 'product.model_code', $product->model_code, 'products.model_code');
        $this->addFact($allowedFacts, 'product.sku', $product->sku, 'products.sku');
        $this->addFact($allowedFacts, 'product.brand', $product->brand?->name, 'brands.name');
        $this->addFact($allowedFacts, 'product.category', $product->category?->name, 'product_categories.name');
        $technicalLabels = [
            'technical_capacity_btu' => ['key' => 'product.rated_cooling_capacity_btu', 'label' => 'rated cooling capacity btu'],
            'capacity_kw' => ['key' => 'product.capacity_kw', 'label' => 'capacity kw'],
            'hp' => ['key' => 'product.hp', 'label' => 'hp'],
            'cooling_type' => ['key' => 'product.cooling_type', 'label' => 'cooling type'],
            'inverter' => ['key' => 'product.inverter', 'label' => 'inverter'],
            'voltage' => ['key' => 'product.phase', 'label' => 'phase voltage'],
            'refrigerant_gas' => ['key' => 'product.refrigerant', 'label' => 'refrigerant'],
            'airflow' => ['key' => 'product.airflow', 'label' => 'airflow'],
            'noise_level' => ['key' => 'product.noise_level', 'label' => 'noise db'],
            'indoor_dimensions' => ['key' => 'product.indoor_dimensions', 'label' => 'indoor dimensions'],
            'outdoor_dimensions' => ['key' => 'product.outdoor_dimensions', 'label' => 'outdoor dimensions'],
            'weight' => ['key' => 'product.weight', 'label' => 'weight'],
            'recommended_area' => ['key' => 'product.recommended_area', 'label' => 'recommended area'],
        ];
        foreach ($legacyTechnical ? $technicalLabels : [] as $resolverKey => $definition) {
            $verified = $this->technicalFacts->getVerified($product, $resolverKey);
            $this->addFact($allowedFacts, $definition['key'], $verified['value'] ?? null, 'ProductTechnicalFactResolver::'.$resolverKey, [
                'label' => $definition['label'],
                'unit' => $resolverKey,
            ]);
        }
        $marketingCapacity = $legacyTechnical ? $this->technicalFacts->get($product, 'marketing_capacity_btu') : null;
        $this->addFact($allowedFacts, 'product.marketing_capacity_btu', $marketingCapacity['value'] ?? null, 'ProductTechnicalFactResolver::marketing_capacity_btu', [
            'label' => 'marketing capacity btu (business grouping only)',
            'unit' => 'marketing_btu',
        ]);
        if ($legacyTechnical) {
            $this->addFact($allowedFacts, 'product.warranty_info', strip_tags((string) $product->warranty_info), 'products.warranty_info');
        }
        $this->addFact($allowedFacts, 'product.regular_price', $product->regular_price, 'products.regular_price');
        $this->addFact($allowedFacts, 'product.sale_price', $product->sale_price, 'products.sale_price');
        $this->addFact($allowedFacts, 'product.vat_enabled', (bool) $product->price_includes_vat, 'products.price_includes_vat');

        $allowedFacts = $this->filterSchemaAiFacts($product, $allowedFacts);
        foreach ($hvac['attributes'] ?? [] as $code => $attribute) {
            $this->addFact($allowedFacts, 'hvac.'.$code, $attribute['value'], 'reviewed_catalogue', [
                'label' => $attribute['label'], 'unit' => $attribute['unit'],
            ]);
        }

        $verifiedFactRegistry = $legacyTechnical ? $this->factRegistry->buildForProduct($product, $allowedFacts)
            : $this->factRegistry->buildFromAllowedFacts($allowedFacts);
        $missingFacts = $legacyTechnical ? $this->missingProductFacts($product) : [];
        if ($legacyTechnical && ! $product->category?->hasTechnicalSchema()) {
            $missingFacts[] = 'category_schema_missing';
        }
        if ($legacyTechnical && ! $this->hasVerifiedSourcePage($product)) {
            $missingFacts[] = 'no_verified_source_page';
        }

        $technicalCapacity = $legacyTechnical ? $this->technicalFacts->getVerified($product, 'technical_capacity_btu') : null;
        $contentEligibility = app(ProductContentEligibilityPolicy::class)->evaluate(
            $product,
            $this->requestedContentScopes($contentTask)
        );
        $technicalContextKeys = [
            'product.rated_cooling_capacity_btu', 'product.capacity_kw', 'product.hp',
            'product.cooling_type', 'product.inverter', 'product.phase', 'product.refrigerant',
            'product.airflow', 'product.noise_level', 'product.indoor_dimensions',
            'product.outdoor_dimensions', 'product.weight', 'product.recommended_area',
        ];
        $usableFactKeys = array_keys($allowedFacts);
        $omittedFactKeys = array_values(array_diff($technicalContextKeys, $usableFactKeys));
        $conflictedFactKeys = [];
        if (in_array(strtolower((string) ($product->technical_capacity_status ?? '')), ['ambiguous', 'conflicted'], true)) {
            foreach (['product.rated_cooling_capacity_btu', 'product.capacity_kw'] as $key) {
                unset($allowedFacts[$key]);
                $conflictedFactKeys[] = $key;
            }
            $usableFactKeys = array_keys($allowedFacts);
            $omittedFactKeys = array_values(array_diff($technicalContextKeys, $usableFactKeys));
        }

        return [
            'prompt_version' => self::PROMPT_VERSION,
            'hvac_catalogue' => $hvac,
            'allowed_facts' => $allowedFacts,
            'marketing_identity_facts' => [
                'capacity_group_btu' => $marketingCapacity['value'] ?? null,
            ],
            'verified_technical_facts' => [
                'rated_cooling_capacity_btu' => $technicalCapacity['value'] ?? null,
            ],
            'capacity_semantics' => [
                'marketing_capacity_btu' => [
                    'value' => $marketingCapacity['value'] ?? null,
                    'meaning' => 'COMMERCIAL_GROUPING_ONLY',
                ],
                'technical_capacity_btu' => [
                    'value' => $technicalCapacity['value'] ?? null,
                    'meaning' => 'AUTHORITATIVE_TECHNICAL_RATED_CAPACITY',
                ],
            ],
            'verified_fact_registry' => $verifiedFactRegistry,
            'fact_status' => [
                'usable_facts' => $usableFactKeys,
                'omitted_facts' => $omittedFactKeys,
                'conflicted_facts' => $conflictedFactKeys,
            ],
            'allowed_claim_scope' => ['identity', 'basic_product_context', 'supplied_technical_facts'],
            'forbidden_claim_scope' => ['missing_or_omitted_technical_facts', 'internal_provenance', 'Product_Data_mutation'],
            'content_eligibility' => $contentEligibility,
            'missing_facts' => array_values(array_unique($missingFacts)),
            'calculation_rules' => [
                'source' => 'verified_hvac_calculation_rules',
                'specific_btu_result_allowed' => false,
                'rule' => 'Do not calculate BTU unless a verified calculation result is provided in allowed facts.',
            ],
            'forbidden_claims' => array_keys((array) config('ai_claim_rules.claims', [])),
            'content_task' => $contentTask,
            'data_completeness' => $this->dataCompleteness($product),
            'product_identity' => [
                'name' => $product->name,
                'model_code' => $product->model_code,
                'sku' => $product->sku,
                'brand' => $product->brand?->name,
                'category' => $product->category?->name,
            ],
            'allowed_content_tasks' => array_keys(array_filter((array) ($contentTask['outputs'] ?? []))),
            'forbidden_update_fields' => config('ai_product_allowed_fields.blocked_product_data_fields', []),
        ];
    }

    public function contentEligibility(Product $product, array $contentTask = []): array
    {
        return app(ProductContentEligibilityPolicy::class)->evaluate(
            $product,
            array_merge(
                $this->requestedContentScopes($contentTask),
                array_filter(['_current_job_item_id' => $contentTask['current_job_item_id'] ?? null])
            )
        );
    }

    private function requestedContentScopes(array $contentTask): array
    {
        if (! empty($contentTask['scope'])) {
            return is_array($contentTask['scope'])
                ? array_values(array_unique($contentTask['scope']))
                : [(string) $contentTask['scope']];
        }
        $outputs = (array) ($contentTask['outputs'] ?? []);
        $scopes = [];
        if (($outputs['seo'] ?? false) || ($outputs['meta_description'] ?? false)) {
            $scopes[] = ProductContentEligibilityPolicy::SEO_META;
        }
        if (($outputs['content'] ?? false) || ($outputs['content_html'] ?? false)) {
            $scopes[] = ProductContentEligibilityPolicy::LONG_DESCRIPTION;
        }
        if (($outputs['faq'] ?? false)) {
            $scopes[] = ProductContentEligibilityPolicy::FAQ;
        }
        if (($contentTask['type'] ?? null) === 'blog_content' || ($outputs['article'] ?? false)) {
            $scopes[] = ProductContentEligibilityPolicy::ARTICLE;
        }

        return $scopes === [] ? [ProductContentEligibilityPolicy::LONG_DESCRIPTION] : $scopes;
    }

    public function buildBlogContext(AiContentJob $job, array $input = []): array
    {
        $payload = is_array($job->input_payload) ? $job->input_payload : [];
        $product = $input['product'] ?? null;

        $context = $product instanceof Product
            ? $this->buildProductContext($product, [
                'type' => 'blog_content',
                'topic' => $input['topic'] ?? $job->topic,
                'category' => $input['category'] ?? null,
                'intent' => $input['intent'] ?? null,
            ])
            : [
                'prompt_version' => self::PROMPT_VERSION,
                'allowed_facts' => [],
                'verified_fact_registry' => [],
                'missing_facts' => [],
                'calculation_rules' => [],
                'forbidden_claims' => array_keys((array) config('ai_claim_rules.claims', [])),
                'content_task' => [
                    'type' => 'blog_content',
                    'topic' => $input['topic'] ?? $job->topic,
                    'category' => $input['category'] ?? null,
                    'intent' => $input['intent'] ?? null,
                ],
                'data_completeness' => ['score' => 0, 'missing_fields' => []],
            ];

        $this->addFact($context['allowed_facts'], 'blog.topic', $job->topic, 'ai_content_jobs.topic');
        $this->addFact($context['allowed_facts'], 'blog.primary_keyword', $job->primary_keyword, 'ai_content_jobs.primary_keyword');
        $this->addFact($context['allowed_facts'], 'blog.category', $job->postCategory?->name, 'post_categories.name');
        $this->addFact($context['allowed_facts'], 'blog.admin_payload', Arr::except($payload, ['api_key', 'secret', 'token']), 'ai_content_jobs.input_payload');

        $btuInputs = $payload['btu_inputs'] ?? [];
        $btuRequired = $this->mentionsBtuCalculation(implode(' ', [
            $job->topic,
            $job->primary_keyword,
            $input['category'] ?? '',
            $payload['topic'] ?? '',
        ]));

        if ($btuRequired) {
            $required = ['area_m2', 'ceiling_height', 'space_type'];
            $missing = array_values(array_filter($required, fn ($key) => blank($btuInputs[$key] ?? null)));
            if ($missing !== []) {
                $context['missing_facts'][] = 'missing_btu_inputs';
                $context['calculation_rules'] = [
                    'source' => 'verified_hvac_calculation_rules',
                    'specific_btu_result_allowed' => false,
                    'missing_inputs' => $missing,
                ];
            } elseif (! array_key_exists((string) $btuInputs['space_type'], BtuCalculatorService::spaceTypeOptions())) {
                $context['missing_facts'][] = 'missing_btu_rule';
                $context['calculation_rules'] = [
                    'source' => 'verified_hvac_calculation_rules',
                    'specific_btu_result_allowed' => false,
                    'unsupported_space_type' => (string) $btuInputs['space_type'],
                ];
            } else {
                $result = app(BtuCalculatorService::class)->calculate(
                    (float) $btuInputs['area_m2'],
                    (float) $btuInputs['ceiling_height'],
                    (string) $btuInputs['space_type'],
                    (int) ($btuInputs['people'] ?? 0),
                    (bool) ($btuInputs['sunlight'] ?? false),
                    (bool) ($btuInputs['heat_equipment'] ?? false),
                );
                $this->addFact($context['allowed_facts'], 'btu_calculator.calculated_btu', $result['calculated_btu'], 'verified_hvac_calculation');
                $this->addFact($context['allowed_facts'], 'btu_calculator.recommended_btu', $result['recommended_btu'], 'verified_hvac_calculation');
                $this->addFact($context['allowed_facts'], 'btu_calculator.recommended_hp', $result['recommended_hp'], 'verified_hvac_calculation');
                $context['calculation_rules'] = [
                    'source' => 'verified_hvac_calculation_rules',
                    'specific_btu_result_allowed' => true,
                    'inputs' => $btuInputs,
                ];
            }
        }

        $context['missing_facts'] = array_values(array_unique($context['missing_facts']));
        $context['policy_module'] = 'blog';
        $context['verified_fact_registry'] = $this->factRegistry->buildFromAllowedFacts($context['allowed_facts'] ?? []);

        return $context;
    }

    public function validatePayload(array &$payload, array $context, array $contentKeys): array
    {
        $context['fact_policy_snapshot'] ??= app(AiGuardPolicy::class)->factSnapshot();
        $text = '';
        foreach ($contentKeys as $key) {
            $value = Arr::get($payload, $key);
            if (is_string($value)) {
                $text .= "\n".$value;
            }
        }

        foreach ((array) Arr::get($payload, 'faq', []) as $faq) {
            if (is_array($faq)) {
                $text .= "\n".($faq['question'] ?? '').' '.($faq['answer'] ?? '');
            }
        }

        $audit = $this->validateText($text, $context, (array) Arr::get($payload, 'used_facts', []));
        $rewrites = [];
        foreach ($audit['policy_decisions'] ?? [] as $decision) {
            if ($decision['disposition'] !== 'AUTO_REWRITE') {
                continue;
            }
            foreach ($contentKeys as $field) {
                if (! is_string($payload[$field] ?? null)) {
                    continue;
                }
                $parts = preg_split('/(?<=<\/p>)|(?<=<\/li>)|(?<=<\/tr>)|(?<=[.!?])\s+/u', $payload[$field], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $kept = [];
                foreach ($parts as $part) {
                    $partAudit = $this->validateText($part, $context);
                    $matches = collect($partAudit['policy_decisions'] ?? [])->contains(fn ($d) => $d['rule'] === $decision['rule'] && $d['disposition'] === 'AUTO_REWRITE');
                    if ($matches) {
                        $rewrites[] = ['field' => $field, 'rule' => $decision['rule'], 'action' => 'omitted_unsupported_claim'];
                    } else {
                        $kept[] = $part;
                    }
                }
                $payload[$field] = implode(' ', $kept);
            }
        }
        if ($rewrites !== []) {
            $text = implode("\n", array_filter(array_map(fn ($field) => is_string($payload[$field] ?? null) ? $payload[$field] : '', $contentKeys)));
            foreach ((array) ($payload['faq'] ?? []) as $faq) {
                if (is_array($faq)) {
                    $text .= "\n".($faq['question'] ?? '').' '.($faq['answer'] ?? '');
                }
            }
            $audit = $this->validateText($text, $context, (array) ($payload['used_facts'] ?? []));
        }
        foreach ($audit['policy_decisions'] ?? [] as $decision) {
            if ($decision['disposition'] !== 'AUTO_REWRITE') {
                continue;
            }
            if ($decision['fallback'] === 'BLOCK') {
                $audit['blocked_claims'][] = $decision['issue'];
            }
            $audit['warnings'][] = 'fact_policy_'.strtolower($decision['fallback']).':'.$decision['rule'];
        }
        $audit['rewrites'] = $rewrites;
        if (collect($audit['policy_decisions'] ?? [])->contains('configured', true) || $rewrites !== []) {
            app(AITechnicalLogger::class)->event('ai_fact_decision', 'evaluated', 'Configured fact policies evaluated.', [
                'module' => $context['policy_module'] ?? 'product', 'policy_version' => $audit['policy_version'] ?? null,
                'decisions' => $audit['policy_decisions'] ?? [], 'rewrites' => $rewrites,
            ]);
        }
        if ($rewrites !== [] || $audit['blocked_claims'] !== []) {
            $audit['status'] = $audit['blocked_claims'] ? 'blocked' : ($audit['warnings'] ? 'completed_with_warnings' : 'verified');
        }

        return $audit;
    }

    public function publicContext(array $context): array
    {
        $facts = [];
        $allowed = (array) ($context['allowed_facts'] ?? []);

        foreach (array_values($allowed) as $index => $fact) {
            $facts[] = [
                'id' => $this->publicFactId($index),
                'name' => $fact['label'] ?? $this->humanFactName((string) array_keys($context['allowed_facts'] ?? [])[$index]),
                'value' => $fact['value'] ?? null,
                'source' => 'dữ liệu đã xác minh',
            ];
        }

        return [
            'product_identity' => $context['product_identity'] ?? [],
            'hvac_catalogue' => $context['hvac_catalogue'] ?? [],
            'marketing_identity_facts' => [
                'capacity_group_btu' => array_key_exists('product.marketing_capacity_btu', $allowed)
                    ? data_get($context, 'marketing_identity_facts.capacity_group_btu')
                    : null,
            ],
            'capacity_semantics' => [
                'marketing_capacity_btu' => [
                    'value' => array_key_exists('product.marketing_capacity_btu', $allowed)
                        ? data_get($context, 'capacity_semantics.marketing_capacity_btu.value')
                        : null,
                    'meaning' => 'COMMERCIAL_GROUPING_ONLY',
                ],
                'technical_capacity_btu' => [
                    'value' => array_key_exists('product.rated_cooling_capacity_btu', $allowed)
                        ? data_get($context, 'capacity_semantics.technical_capacity_btu.value')
                        : null,
                    'meaning' => 'AUTHORITATIVE_TECHNICAL_RATED_CAPACITY',
                ],
            ],
            // Provider-visible facts use the same public IDs as allowed_facts.
            // The internal rated-capacity map remains available only inside
            // the server-side context and must not create a second contract.
            'verified_technical_facts' => $facts,
            'allowed_facts' => $facts,
            'fact_status' => $context['fact_status'] ?? ['usable_facts' => [], 'omitted_facts' => [], 'conflicted_facts' => []],
            'allowed_claim_scope' => $context['allowed_claim_scope'] ?? [],
            'forbidden_claim_scope' => $context['forbidden_claim_scope'] ?? [],
            'content_eligibility' => $context['content_eligibility'] ?? [],
            'missing_technical_facts' => $context['missing_facts'] ?? [],
            'missing_facts' => $context['missing_facts'] ?? [],
            'allowed_content_tasks' => $context['allowed_content_tasks'] ?? [],
            'forbidden_update_fields' => $context['forbidden_update_fields'] ?? [],
            'calculation_notes' => [
                'specific_btu_result_allowed' => (bool) Arr::get($context, 'calculation_rules.specific_btu_result_allowed', false),
                'missing_inputs' => Arr::get($context, 'calculation_rules.missing_inputs', []),
            ],
            'forbidden_claims' => $context['forbidden_claims'] ?? [],
            'content_task' => $context['content_task'] ?? [],
            'data_completeness' => $context['data_completeness'] ?? [],
        ];
    }

    public function validateText(string $html, array $context, array $usedFacts = []): array
    {
        $plain = $this->utf8Validator->cleanString($this->plainText($html), 'ai_governance_text');
        $ascii = Str::ascii(Str::lower($plain));

        $warnings = [];
        $blockedClaims = [];
        $validationLog = [];
        $used = $this->validateUsedFacts($usedFacts, $context, $warnings);

        // Layer 1: Technical Fact Validation (context-aware classification)
        $technical = $this->technicalFactValidator->validateText($plain, $context);
        $warnings = array_merge($warnings, $technical['warnings'] ?? []);
        $blockedClaims = array_merge($blockedClaims, $technical['blocked_claims'] ?? []);
        $used = array_merge($used, $technical['used_facts'] ?? []);
        $validationLog = array_merge($validationLog, $technical['log'] ?? []);

        // Layer 2: Business Claim Validation (VAT, warranty, etc. - never blocks)
        $business = $this->businessClaimValidator->validate($plain, $context);
        $warnings = array_merge($warnings, $business['warnings'] ?? []);
        $validationLog = array_merge($validationLog, $business['log'] ?? []);

        // Layer 3: Content Safety Validation (UTF-8, code leaks, XSS - critical blocks)
        $safety = $this->contentSafetyValidator->validate($plain);
        $warnings = array_merge($warnings, $safety['warnings'] ?? []);
        $blockedClaims = array_merge($blockedClaims, $safety['blocked_claims'] ?? []);
        $validationLog = array_merge($validationLog, $safety['log'] ?? []);

        // Legacy claim engine for backward compatibility (forbidden marketing claims)
        $claims = $this->claimEngine->detect($plain, $context);
        $warnings = array_merge($warnings, $claims['warnings'] ?? []);
        $blockedClaims = array_merge($blockedClaims, $claims['blocked_claims'] ?? []);

        // Price claims still verified against allowed numbers
        $allowedNumbers = $this->allowedNumbers($context);
        $allowedRanges = $this->allowedNumberRanges($context);
        if (app(AiGuardPolicy::class)->fact('price', $context['policy_module'] ?? 'product', $context['fact_policy_snapshot'] ?? null)['mode'] !== 'OFF'
            && preg_match_all('/(\d{1,3}(?:[.,]\d{3})*(?:[.,]\d+)?|\d+)\s*(VND|VNĐ|đ|dong)\b/iu', $plain, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $number = $this->normalizeNumber($match[1]);
                if (! $this->numberAllowed($number, 'vnd', $allowedNumbers, $allowedRanges)) {
                    $claim = trim($match[0]);
                    $warnings[] = 'unverified_price_claim:'.$claim;
                }
            }
        }

        // Soft qualitative claims (missing airflow/noise sources produce warnings, not blocks)
        if (in_array('missing_airflow', $context['missing_facts'] ?? [], true)
            && preg_match('/\b(luu luong gio|gio manh|thoi gio manh|phan phoi gio manh)\b/u', $ascii)) {
            $warnings[] = 'missing_airflow';
        }

        if (in_array('missing_noise_level', $context['missing_facts'] ?? [], true)
            && preg_match('/\b(em ai|do on thap|van hanh em)\b/u', $ascii)) {
            $warnings[] = 'missing_noise_level';
        }

        // Determine final status based on severity
        $status = $this->determineValidationStatus($blockedClaims, $warnings, $technical, $safety);

        $audit = app(AiGuardPolicy::class)->applyFacts([
            'status' => $status,
            'warnings' => IssueList::normalize($warnings),
            'blocked_claims' => IssueList::normalize($blockedClaims),
            'used_facts' => IssueList::normalize($used),
            'technical_claims' => $technical['technical_claims'] ?? [],
            'rewritable_claims' => $technical['rewritable_claims'] ?? [],
            'business_claims' => $business['allowed_claims'] ?? [],
            'validation_log' => $validationLog,
            'calculation_source' => Arr::get($context, 'calculation_rules.specific_btu_result_allowed')
                ? 'verified_hvac_calculation'
                : null,
        ], $plain, $context['policy_module'] ?? (isset($context['product_identity']) ? 'product' : 'blog'), $context['fact_policy_snapshot'] ?? null);
        $hvacBlocks = \App\Services\Catalogue\HvacContentFacts::violations($plain, $context['hvac_catalogue'] ?? []);
        if ($hvacBlocks !== []) {
            $audit['blocked_claims'] = IssueList::normalize(array_merge($audit['blocked_claims'], $hvacBlocks));
            $audit['status'] = 'blocked';
        }

        return $audit;
    }

    /**
     * Determine validation status using severity classification.
     *
     * critical: blocks (code leaks, XSS, mojibake, fake SKU/model)
     * warning: completed_with_warnings (unverified claims rewritten)
     * review: needs_review (claims possibly correct but unverified)
     */
    private function determineValidationStatus(array $blockedClaims, array $warnings, array $technical, array $safety): string
    {
        // Critical safety issues always block
        if ($blockedClaims !== []) {
            return 'blocked';
        }

        // If there are rewritable technical claims, mark as needs rewrite (not blocked)
        if (! empty($technical['rewritable_claims'])) {
            return 'completed_with_warnings';
        }

        // If there are any warnings, mark accordingly
        if ($warnings !== []) {
            return 'completed_with_warnings';
        }

        return 'verified';
    }

    public function dataCompleteness(Product $product): array
    {
        $missing = $this->missingProductFacts($product);
        $total = count(self::TECHNICAL_FIELDS);
        $score = (int) round((($total - count($missing)) / max(1, $total)) * 100);

        return [
            'score' => max(0, min(100, $score)),
            'missing_fields' => $missing,
        ];
    }

    private function addFact(array &$facts, string $key, mixed $value, string $source, array $meta = []): void
    {
        if (blank($value) && $value !== 0 && $value !== false) {
            return;
        }

        $facts[$key] = array_filter([
            'value' => $value,
            'source' => $source,
            'label' => $meta['label'] ?? null,
            'unit' => $meta['unit'] ?? null,
            'aliases' => $meta['aliases'] ?? null,
        ], fn ($item) => $item !== null && $item !== []);
    }

    private function filterSchemaAiFacts(Product $product, array $facts): array
    {
        if (! $product->category?->hasTechnicalSchema()) {
            return $facts;
        }

        $allowedSchemaKeys = array_map(
            fn (array $field): string => $field['key'],
            $product->category->technicalSchemaFieldsFor('ai')
        );

        $factToSchemaKey = [
            // `capacity_btu` is the legacy schema key; source-backed wall
            // mounted schemas use the explicit `technical_capacity_btu` key.
            'product.rated_cooling_capacity_btu' => ['technical_capacity_btu', 'capacity_btu'],
            'product.capacity_kw' => 'capacity_kw',
            'product.hp' => 'hp',
            'product.cooling_type' => 'cooling_type',
            'product.inverter' => 'inverter',
            'product.phase' => 'voltage',
            'product.refrigerant' => 'refrigerant',
            'product.airflow' => 'airflow',
            'product.noise_level' => 'noise_level',
            'product.indoor_dimensions' => 'indoor_dimensions',
            'product.outdoor_dimensions' => 'outdoor_dimensions',
            'product.weight' => 'weight',
            'product.recommended_area' => 'recommended_area',
            'product.warranty_info' => 'warranty',
        ];

        return array_filter($facts, function (array $fact, string $factKey) use ($allowedSchemaKeys, $factToSchemaKey): bool {
            if (! str_starts_with($factKey, 'product.technical_specs_json.') && ! isset($factToSchemaKey[$factKey])) {
                return true;
            }

            $schemaKeys = (array) ($factToSchemaKey[$factKey] ?? []);

            return array_intersect($schemaKeys, $allowedSchemaKeys) !== [];
        }, ARRAY_FILTER_USE_BOTH);
    }

    private function schemaAllowsAiFact(Product $product, string $key): bool
    {
        if (! $product->category?->hasTechnicalSchema()) {
            return true;
        }

        $schemaKey = $product->category->normalizeTechnicalSchemaKey($key);

        return in_array(
            $schemaKey,
            array_map(fn (array $field): string => $field['key'], $product->category->technicalSchemaFieldsFor('ai')),
            true
        );
    }

    private function missingProductFacts(Product $product): array
    {
        $missing = [];
        foreach (self::TECHNICAL_FIELDS as $field => $warning) {
            $resolverKey = $field === 'btu' ? 'technical_capacity_btu' : ($field === 'power_consumption' ? 'power_input_kw' : $field);
            if (blank($this->technicalFacts->getVerified($product, $resolverKey))) {
                $missing[] = $warning;
            }
        }

        if (blank($product->warranty_info)) {
            $missing[] = 'missing_warranty_policy';
        }

        if (blank($product->sale_price) && blank($product->regular_price)) {
            $missing[] = 'missing_price';
        }

        if (! $this->hasVerifiedSourcePage($product)) {
            $missing[] = 'no_verified_source_page';
        }

        return array_values(array_unique($missing));
    }

    private function hasVerifiedSourcePage(Product $product): bool
    {
        return $this->technicalFacts->hasVerifiedSourcePage($product);
    }

    private function flattenSpecs(array $specs): array
    {
        return collect($specs)
            ->filter(fn ($item) => is_array($item))
            ->map(function (array $item): array {
                $key = (string) ($item['key'] ?? '');

                return [
                    'key' => $key,
                    'label' => (string) ($item['label'] ?? $key ?: ($item['name'] ?? '')),
                    'value' => (string) ($item['value'] ?? $item['text'] ?? ''),
                ];
            })
            ->filter(fn ($item) => $item['label'] !== '' || $item['value'] !== '')
            ->values()
            ->all();
    }

    private function mentionsBtuCalculation(string $text): bool
    {
        $ascii = Str::ascii(Str::lower($text));

        return Str::contains($ascii, [
            'btu',
            'cong suat',
            'dien tich',
            'tai lanh',
            'm2',
            'nha xuong',
            'van phong',
            'showroom',
        ]);
    }

    private function validateUsedFacts(array $usedFacts, array $context, array &$warnings): array
    {
        $allowedKeys = array_keys($context['allowed_facts'] ?? []);
        $lookup = $this->usedFactLookup($context);
        $used = [];

        foreach (IssueList::normalize($usedFacts) as $fact) {
            if ($fact === '') {
                continue;
            }

            if (! in_array($fact, $allowedKeys, true)) {
                $resolved = $lookup[$this->factLookupToken($fact)] ?? null;
                if ($resolved === null) {
                    $warnings[] = 'unverified_used_fact:'.$fact;

                    continue;
                }

                $used[] = $resolved;

                continue;
            }

            $used[] = $fact;
        }

        return array_values(array_unique($used));
    }

    private function usedFactLookup(array $context): array
    {
        $lookup = [];

        foreach (array_values($context['allowed_facts'] ?? []) as $index => $fact) {
            $key = array_keys($context['allowed_facts'] ?? [])[$index];
            $tokens = [
                $key,
                $this->publicFactId($index),
                $this->humanFactName((string) $key),
                $fact['label'] ?? null,
                $fact['value'] ?? null,
            ];

            foreach ((array) ($fact['aliases'] ?? []) as $alias) {
                $tokens[] = $alias;
            }

            if (isset($fact['label'], $fact['value'])) {
                $tokens[] = trim($fact['label'].' '.$fact['value']);
                $tokens[] = trim($fact['label'].': '.$fact['value']);
            }

            foreach ($tokens as $token) {
                if (! is_scalar($token)) {
                    continue;
                }

                $normalized = $this->factLookupToken((string) $token);
                if ($normalized !== '' && ! isset($lookup[$normalized])) {
                    $lookup[$normalized] = $key;
                }
            }
        }

        return $lookup;
    }

    private function factLookupToken(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = Str::ascii(Str::lower($value));
        $value = preg_replace('/[^a-z0-9.\/-]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function publicFactId(int $index): string
    {
        return 'fact_'.($index + 1);
    }

    private function allowedNumbers(array $context): array
    {
        $numbers = [];
        foreach ($context['allowed_facts'] ?? [] as $key => $fact) {
            $value = $fact['value'] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            $haystack = $key.' '.$this->plainText(is_scalar($value) ? (string) $value : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''));
            if (! preg_match_all('/(\d{1,3}(?:[.,]\d{3})*(?:[.,]\d+)?|\d+)\s*(BTU|kW|HP|m2|m²|dB|Pa|mm|kg|W|A)?\b/iu', $haystack, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                $unit = Str::lower((string) ($match[2] ?? ''));
                $unit = $unit === 'm²' ? 'm2' : $unit;
                $number = $this->normalizeNumber($match[1]);

                if ($unit === '') {
                    $unit = $this->inferUnitFromFact($key, $fact);
                }

                if ($unit !== '') {
                    $numbers[$unit][] = $number;
                }
            }
        }

        return array_map(fn ($values) => array_values(array_unique($values)), $numbers);
    }

    private function allowedNumberRanges(array $context): array
    {
        $ranges = [];

        foreach ($context['allowed_facts'] ?? [] as $key => $fact) {
            $value = $fact['value'] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            $haystack = $key.' '.$this->plainText(is_scalar($value) ? (string) $value : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''));
            if (! preg_match_all('/(\d{1,3}(?:[.,]\d{3})*(?:[.,]\d+)?|\d+)\s*(?:-|–|đến|to)\s*(\d{1,3}(?:[.,]\d{3})*(?:[.,]\d+)?|\d+)\s*(BTU|kW|HP|m2|m²|dB|Pa|mm|kg|W|A)?\b/iu', $haystack, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                $unit = Str::lower((string) ($match[3] ?? ''));
                $unit = $unit === 'm²' ? 'm2' : $unit;

                if ($unit === '') {
                    $unit = $this->inferUnitFromFact($key, $fact);
                }

                if ($unit === '') {
                    continue;
                }

                $from = $this->normalizeNumber($match[1]);
                $to = $this->normalizeNumber($match[2]);
                $ranges[$unit][] = [
                    'min' => min($from, $to),
                    'max' => max($from, $to),
                ];
            }
        }

        return $ranges;
    }

    private function inferUnitFromFactKey(string $key): string
    {
        return match (true) {
            Str::contains($key, ['capacity_btu', 'calculated_btu', 'recommended_btu']) => 'btu',
            Str::contains($key, 'capacity_kw') => 'kw',
            Str::contains($key, 'hp') => 'hp',
            Str::contains($key, ['power_consumption', 'cong suat tieu thu', 'consumption']) => 'kw',
            Str::contains($key, ['esp', 'external static pressure', 'static pressure', 'ap suat tinh', 'cot ap']) => 'pa',
            Str::contains($key, 'noise') => 'db',
            Str::contains($key, ['weight', 'trong luong', 'khoi luong', 'mass']) => 'kg',
            Str::contains($key, ['refrigerant_charge', 'factory_charge', 'charge_kg', 'gas nap', 'luong gas', 'nap san']) => 'kg',
            Str::contains($key, 'dimensions') => 'mm',
            Str::contains($key, ['pipe', 'ong dong', 'duong kinh']) => 'mm',
            Str::contains($key, 'area') => 'm2',
            Str::contains($key, ['regular_price', 'sale_price']) => 'vnd',
            default => '',
        };
    }

    private function inferUnitFromFact(string $key, array $fact): string
    {
        $unit = (string) ($fact['unit'] ?? '');
        if ($unit !== '') {
            return $unit;
        }

        $value = $fact['value'] ?? '';
        $tokens = [
            $key,
            $fact['label'] ?? '',
            is_scalar($value) ? (string) $value : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
        ];
        foreach ((array) ($fact['aliases'] ?? []) as $alias) {
            if (is_scalar($alias)) {
                $tokens[] = (string) $alias;
            }
        }

        return $this->inferUnitFromFactKey(Str::ascii(Str::lower(implode(' ', $tokens))));
    }

    private function inferUnitFromSpec(array $spec): string
    {
        $haystack = Str::ascii(Str::lower(trim(implode(' ', [
            $spec['key'] ?? '',
            $spec['label'] ?? '',
            $spec['value'] ?? '',
        ]))));

        if (preg_match('/\b(btu|kw|hp|db|pa|mm|kg|w|a|m2)\b/u', $haystack, $match)) {
            return $match[1];
        }

        if (preg_match('/(?:^|[^a-z])kg(?:[^a-z]|$)/u', $haystack)) {
            return 'kg';
        }

        return $this->inferUnitFromFactKey($haystack);
    }

    private function numberAllowed(float $number, string $unit, array $allowedNumbers, array $allowedRanges = []): bool
    {
        $unit = Str::lower($unit);
        if (! in_array($unit, self::NUMERIC_UNITS, true)) {
            return true;
        }

        if ($unit !== 'vnd') {
            return true;
        }

        foreach ($allowedNumbers[$unit] ?? [] as $allowed) {
            $tolerance = max(0.01, abs($allowed) * 0.01);
            if (abs($number - $allowed) <= $tolerance) {
                return true;
            }
        }

        foreach ($allowedRanges[$unit] ?? [] as $range) {
            $min = (float) ($range['min'] ?? 0);
            $max = (float) ($range['max'] ?? 0);
            $tolerance = max(0.01, max(abs($min), abs($max)) * 0.01);
            if ($number >= ($min - $tolerance) && $number <= ($max + $tolerance)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeNumber(string $number): float
    {
        $number = trim($number);
        if (preg_match('/^\d{1,3}(?:[.,]\d{3})+(?:[.,]\d+)?$/', $number)) {
            $lastSeparator = max(strrpos($number, '.'), strrpos($number, ','));
            $decimalLength = strlen($number) - $lastSeparator - 1;

            if ($decimalLength === 3) {
                return (float) str_replace(['.', ','], '', $number);
            }
        }

        if (str_contains($number, ',') && ! str_contains($number, '.')) {
            $number = str_replace(',', '.', $number);
        } else {
            $number = str_replace(',', '', $number);
        }

        return (float) $number;
    }

    private function hasAllowedFact(array $context, string $key): bool
    {
        return filled($context['allowed_facts'][$key]['value'] ?? null);
    }

    private function claimAllowedByConfig(string $code, array $context): bool
    {
        $rule = (array) config('ai_claim_rules.claims.'.$code, []);

        foreach ((array) ($rule['allow_if'] ?? []) as $key) {
            if ($this->sourceValueAllowsClaim(Arr::get($context, 'allowed_facts.'.$key.'.value'))) {
                return true;
            }

            foreach ((array) Arr::get($context, 'verified_fact_registry', []) as $fact) {
                if (($fact['fact_key'] ?? null) === $key && $this->sourceValueAllowsClaim($fact['original_value'] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sourceValueAllowsClaim(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filled($value);
    }

    private function humanFactName(string $key): string
    {
        return match (true) {
            Str::contains($key, 'name') => 'tên sản phẩm',
            Str::contains($key, 'model_code') => 'mã model',
            Str::contains($key, 'sku') => 'mã hàng',
            Str::contains($key, 'brand') => 'thương hiệu',
            Str::contains($key, 'category') => 'danh mục',
            Str::contains($key, 'capacity_btu'), Str::contains($key, 'recommended_btu'), Str::contains($key, 'calculated_btu') => 'công suất BTU',
            Str::contains($key, 'capacity_kw') => 'công suất kW',
            Str::contains($key, 'hp') => 'công suất HP',
            Str::contains($key, 'airflow') => 'lưu lượng gió',
            Str::contains($key, 'noise') => 'độ ồn',
            Str::contains($key, 'refrigerant') => 'gas lạnh',
            Str::contains($key, 'phase'), Str::contains($key, 'voltage') => 'điện áp',
            Str::contains($key, 'dimensions') => 'kích thước',
            Str::contains($key, 'weight') => 'trọng lượng',
            Str::contains($key, 'area') => 'diện tích đề nghị',
            Str::contains($key, 'warranty') => 'thông tin bảo hành',
            Str::contains($key, 'price') => 'giá sản phẩm',
            Str::contains($key, 'topic') => 'chủ đề bài viết',
            Str::contains($key, 'keyword') => 'từ khóa chính',
            default => 'dữ liệu sản phẩm đã xác minh',
        };
    }

    private function plainText(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
