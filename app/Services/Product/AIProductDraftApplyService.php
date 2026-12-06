<?php

namespace App\Services\Product;

use App\Models\AiProductContentVersion;
use App\Models\AiProductDraft;
use App\Models\AiProductDraftApplyAudit;
use App\Models\Faq;
use App\Models\Product;
use App\Models\Tag;
use App\Models\User;
use App\Services\AI\AiProductWarningClassifier;
use App\Services\AI\BulkRuntimeAuthorizationService;
use App\Services\AI\ContentDraftEditor;
use App\Services\AI\ProductAiApplyReadiness;
use App\Services\AI\SingleOperatorControlledRolloutPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Explicit human-approved, content-layer-only draft application boundary.
 * This service is intentionally separate from generation and from the legacy
 * applyLatestDraft path so approval cannot be inferred from job status.
 */
class AIProductDraftApplyService
{
    private const FIELD_MAP = [
        'excerpt' => 'short_description',
        'content_html' => 'long_description',
        'seo_title' => 'seo_title',
        'meta_description' => 'seo_description',
        'og_title' => 'og_title',
        'og_description' => 'og_description',
        'merchant_title' => 'merchant_title',
        'merchant_description' => 'merchant_description',
    ];

    private const PATCH_FIELDS = ['tags', 'faq'];

    private const FORBIDDEN = [
        'model', 'model_code', 'sku', 'brand', 'brand_id', 'category', 'category_id',
        'price', 'regular_price', 'sale_price', 'btu', 'marketing_capacity_btu',
        'technical_capacity_btu', 'technical_capacity_status', 'specs_json',
        'technical_specs', 'technical_specs_json', 'catalog_provenance',
        'catalog_source_id', 'catalog_model_id', 'capacity_kw', 'power_input_kw',
        'ai_status', 'ai_last_run_at', 'updated_at',
    ];

    public function __construct(private readonly AIProductContentSystem $contentSystem) {}

    /** One explicit operator decision; both existing audit steps commit together. */
    public function approveAndApply(AiProductDraft $draft, User $actor, string $note = '', bool $warningOverride = false, ?string $confirmation = null, bool $injectFailure = false, ?array $approvedFields = null): array
    {
        if (! $actor->is_active || ! $actor->isSuperAdmin()) {
            throw new RuntimeException('SUPER_ADMIN_REQUIRED');
        }
        $authorization = app(BulkRuntimeAuthorizationService::class);
        $authorization->requireApprove($actor);
        $authorization->requireApply($actor);

        return DB::transaction(function () use ($draft, $actor, $note, $warningOverride, $confirmation, $injectFailure, $approvedFields): array {
            $locked = AiProductDraft::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            Product::query()->whereKey($locked->product_id)->lockForUpdate()->firstOrFail();
            if ($locked->applied_at) {
                return $this->apply($locked, $actor->id, false, $confirmation);
            }
            $eligibility = $this->eligibility($locked);
            if (! $eligibility['eligible_for_approval']) {
                throw new RuntimeException(implode(', ', $eligibility['reasons']) ?: 'DRAFT_NOT_REVIEWABLE');
            }
            $this->approve($locked, $actor->id, $actor, $note, $approvedFields, $warningOverride);

            return $this->apply($locked->fresh(), $actor->id, $injectFailure, $confirmation);
        });
    }

    public function reviewChanges(AiProductDraft $draft): array
    {
        $payload = $this->payload($draft);
        $product = $draft->product()->with(['tags', 'faqs'])->firstOrFail();
        $changes = [];
        foreach ($this->approvedFieldsForDraft($draft, $payload) as $field) {
            $before = isset(self::FIELD_MAP[$field]) ? $product->getAttribute(self::FIELD_MAP[$field])
                : ($field === 'tags' ? $product->tags->pluck('name')->all() : $product->faqs->map->only(['question', 'answer'])->all());
            $changes[$field] = [
                'label' => ProductAiApplyReadiness::FIELD_LABELS[$field] ?? $field,
                'before' => is_array($before) ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : (string) $before,
                'after' => is_array($payload[$field] ?? null) ? json_encode($payload[$field], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : (string) ($payload[$field] ?? ''),
            ];
        }

        return $changes;
    }

    public function payloadHash(array $payload): string
    {
        return hash('sha256', (string) json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        ));
    }

    public function approve(AiProductDraft $draft, int $approvedBy, User $actor, string $reviewNote = '', ?array $approvedFields = null, bool $warningOverride = false): AiProductDraft
    {
        app(BulkRuntimeAuthorizationService::class)->requireApprove($actor);
        if ($approvedBy !== (int) $actor->getKey()) {
            throw new RuntimeException('APPROVAL_ACTOR_MISMATCH');
        }
        if (app(SingleOperatorControlledRolloutPolicy::class)->active()) {
            app(SingleOperatorControlledRolloutPolicy::class)->assertAction($actor, 'APPROVE');
        }
        if (! in_array((string) $draft->status, ['needs_review', 'REVIEW_REQUIRED'], true)) {
            throw new RuntimeException('DRAFT_NOT_REVIEWABLE');
        }

        $payload = $this->payload($draft);
        $this->assertSafePayload($payload);
        $this->assertFactCheck($payload);
        $warnings = array_values(array_filter(array_map('strval', (array) ($draft->warnings_json ?? []))));
        $product = $draft->product()->with('brand')->firstOrFail();
        $warningClassification = app(AiProductWarningClassifier::class)->classify($warnings, $payload, $product);
        if ($warningClassification['hard_blockers'] !== []) {
            throw new RuntimeException('FACT_CHECK_BLOCKED: '.implode(', ', array_column($warningClassification['hard_blockers'], 'code')));
        }
        if ($warningClassification['soft_warnings'] !== [] && ! $warningOverride) {
            throw new RuntimeException('WARNING_OVERRIDE_CONFIRMATION_REQUIRED');
        }

        $fields = $approvedFields === null
            ? $this->approvedFieldsForDraft($draft, $payload)
            : array_values(array_intersect($this->approvedFieldsForDraft($draft, $payload), array_values(array_unique($approvedFields))));
        if ($fields === []) {
            throw new RuntimeException('NO_APPROVED_FIELDS');
        }
        $identity = $this->identity($product);

        $draft->forceFill([
            'approval_status' => 'APPROVED_FOR_APPLY',
            'approved_by' => $approvedBy,
            'approved_at' => now(),
            'review_note' => $reviewNote,
            'warning_override' => $warningOverride,
            'warnings_at_approval' => $warnings,
            'approved_payload_hash' => $this->payloadHash($payload),
            'approved_content_hash' => $this->contentHash($product),
            'approved_technical_context_hash' => $this->contentSystem->technicalContextHash($product),
            'approved_identity_json' => $identity,
            'approved_fields_json' => $fields,
        ])->save();

        return $draft->refresh();
    }

    public function reject(AiProductDraft $draft, int $reviewer, string $note = '', ?User $actor = null): AiProductDraft
    {
        $actor ??= User::findOrFail($reviewer);
        app(BulkRuntimeAuthorizationService::class)->requireApprove($actor);
        if ($reviewer !== (int) $actor->getKey()) {
            throw new RuntimeException('REJECTION_ACTOR_MISMATCH');
        }
        if ($denial = app(SingleOperatorControlledRolloutPolicy::class)->denialFor($actor, 'REVIEW')) {
            throw new RuntimeException($denial);
        }
        if (trim($note) === '') {
            throw new RuntimeException('REJECTION_REASON_REQUIRED');
        }
        if ($draft->approval_status === 'APPROVED_FOR_APPLY' || $draft->applied_at) {
            throw new RuntimeException('APPROVAL_ALREADY_COMMITTED');
        }
        if (! in_array((string) $draft->status, ['needs_review', 'REVIEW_REQUIRED'], true)) {
            throw new RuntimeException('DRAFT_NOT_REVIEWABLE');
        }

        $draft->forceFill([
            'status' => 'rejected',
            'approval_status' => 'REJECTED',
            'approved_by' => null,
            'approved_at' => null,
            'rejected_by' => $reviewer,
            'rejected_at' => now(),
            'review_note' => $note,
        ])->save();

        return $draft->refresh();
    }

    public function discard(AiProductDraft $draft, int $reviewer, string $note, ?User $actor = null): AiProductDraft
    {
        $actor ??= User::findOrFail($reviewer);
        app(BulkRuntimeAuthorizationService::class)->requireApprove($actor);
        if ($reviewer !== (int) $actor->getKey()) {
            throw new RuntimeException('DISCARD_ACTOR_MISMATCH');
        }
        if ($denial = app(SingleOperatorControlledRolloutPolicy::class)->denialFor($actor, 'REVIEW')) {
            throw new RuntimeException($denial);
        }
        if ($draft->approval_status === 'APPROVED_FOR_APPLY' || $draft->applied_at) {
            throw new RuntimeException('APPROVAL_ALREADY_COMMITTED');
        }
        if (! in_array((string) $draft->status, ['needs_review', 'REVIEW_REQUIRED'], true)) {
            throw new RuntimeException('DRAFT_NOT_REVIEWABLE');
        }
        if (trim($note) === '') {
            throw new RuntimeException('DISCARD_REASON_REQUIRED');
        }

        $draft->forceFill([
            'status' => 'discarded',
            'approval_status' => 'DISCARDED',
            'approved_by' => null,
            'approved_at' => null,
            'discarded_by' => $reviewer,
            'discarded_at' => now(),
            'review_note' => $note,
        ])->save();

        return $draft->refresh();
    }

    public function supersedeForRegeneration(AiProductDraft $draft, User $actor): AiProductDraft
    {
        app(BulkRuntimeAuthorizationService::class)->requireGenerate($actor);
        if (! in_array((string) $draft->status, ['needs_review', 'REVIEW_REQUIRED'], true)) {
            throw new RuntimeException('DRAFT_NOT_REVIEWABLE');
        }

        $draft->forceFill([
            'status' => 'rejected',
            'approval_status' => 'REJECTED',
            'rejected_by' => $actor->getKey(),
            'rejected_at' => now(),
            'review_note' => 'Superseded by an explicit regenerate action',
        ])->save();

        $item = $draft->job?->items()->where('draft_id', $draft->id)->first();
        if ($item) {
            $item->forceFill([
                'status' => 'completed',
                'canonical_status' => 'DONE',
                'status_reason' => 'SUPERSEDED_FOR_REGENERATION',
                'finished_at' => now(),
            ])->save();
        }

        return $draft->refresh();
    }

    /**
     * Read-only gate used before human approval. It never changes draft or Product state.
     */
    public function eligibility(AiProductDraft $draft): array
    {
        $payload = $this->payload($draft);
        $reasons = [];
        try {
            $this->assertSafePayload($payload);
            $this->assertFactCheck($payload);
        } catch (RuntimeException $e) {
            $reasons[] = $e->getMessage();
        }
        $product = $draft->product()->with('brand')->first();
        if (! $product) {
            $reasons[] = 'PRODUCT_NOT_FOUND';
        }
        if ($product && ! hash_equals($this->contentSystem->technicalContextHash($product), (string) data_get($draft->token_usage_json, 'technical_context_hash'))) {
            $reasons[] = 'STALE_TECHNICAL_CONTEXT';
        }
        $hash = $this->payloadHash($payload);

        return [
            'eligible_for_approval' => $reasons === [] && $draft->status === 'needs_review',
            'approved' => false,
            'payload_hash_valid' => true,
            'payload_hash' => $hash,
            'technical_context_fresh' => ! in_array('STALE_TECHNICAL_CONTEXT', $reasons, true),
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    /** @return array{result:string,fields_applied:array,before_hash:string,after_hash:?string,version_id:?int} */
    public function apply(AiProductDraft $draft, int $actorId, bool $injectFailure = false, ?string $confirmation = null): array
    {
        $actor = User::findOrFail($actorId);
        app(BulkRuntimeAuthorizationService::class)->requireApply($actor);
        if (app(SingleOperatorControlledRolloutPolicy::class)->active()) {
            app(SingleOperatorControlledRolloutPolicy::class)->assertAction($actor, 'APPLY');
        }
        if ($draft->applied_at) {
            return ['result' => 'NOOP_ALREADY_APPLIED', 'fields_applied' => $draft->approved_fields_json ?? [], 'before_hash' => '', 'after_hash' => null, 'version_id' => null];
        }
        if ($draft->approval_status !== 'APPROVED_FOR_APPLY') {
            throw new RuntimeException('DRAFT_NOT_APPROVED');
        }
        $readiness = app(ProductAiApplyReadiness::class)->resolve($draft);
        if ($readiness['hard_blockers'] !== []) {
            throw new RuntimeException('FACT_CHECK_BLOCKED: '.implode(', ', array_column($readiness['hard_blockers'], 'code')));
        }
        if (app(SingleOperatorControlledRolloutPolicy::class)->active()) {
            app(SingleOperatorControlledRolloutPolicy::class)->assertExplicitApplyConfirmation($confirmation, $this->productLabel($draft));
        }

        $payload = $this->payload($draft);
        if (! hash_equals((string) $draft->approved_payload_hash, $this->payloadHash($payload))) {
            throw new RuntimeException('APPROVED_PAYLOAD_HASH_MISMATCH');
        }

        $product = $draft->product()->with(['brand', 'tags', 'faqs'])->firstOrFail();
        $currentContext = $this->contentSystem->technicalContextHash($product);
        if (! hash_equals((string) $draft->approved_technical_context_hash, $currentContext)) {
            throw new RuntimeException('STALE_TECHNICAL_CONTEXT');
        }
        if (! $this->sameIdentity($this->identity($product), (array) ($draft->approved_identity_json ?? []))) {
            throw new RuntimeException('PRODUCT_IDENTITY_MISMATCH');
        }
        if (! $draft->approved_content_hash || ! hash_equals((string) $draft->approved_content_hash, $this->contentHash($product))) {
            throw new RuntimeException('STALE_PRODUCT_CONTENT');
        }
        $this->assertSafePayload($payload);
        $this->assertFactCheck($payload);

        $fields = array_values(array_intersect($draft->approved_fields_json ?? [], array_merge(array_keys(self::FIELD_MAP), self::PATCH_FIELDS)));
        $beforeHash = $this->contentHash($product);
        $versionId = null;
        $afterHash = null;

        try {
            DB::transaction(function () use ($draft, $actorId, $product, $payload, $fields, $beforeHash, $currentContext, $injectFailure, &$versionId, &$afterHash): void {
                $lockedDraft = AiProductDraft::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
                if ($studio = data_get($lockedDraft->token_usage_json, 'studio')) {
                    app(ContentDraftEditor::class)->assertReadyForApply($studio,
                        (string) data_get($lockedDraft->normalized_output_json, 'content_html'));
                }
                if ($lockedDraft->applied_at) {
                    throw new RuntimeException('NOOP_ALREADY_APPLIED');
                }
                Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $draft->refresh();
                $product->refresh()->load(['brand', 'tags', 'faqs']);
                if ($draft->approval_status !== 'APPROVED_FOR_APPLY') {
                    throw new RuntimeException('DRAFT_NOT_APPROVED');
                }
                if (! hash_equals((string) $draft->approved_content_hash, $this->contentHash($product))) {
                    throw new RuntimeException('STALE_PRODUCT_CONTENT');
                }

                $version = AiProductContentVersion::create([
                    'product_id' => $product->id,
                    'old_excerpt' => $product->short_description,
                    'old_content' => $product->long_description,
                    'old_seo_json' => [
                        'seo_title' => $product->seo_title,
                        'seo_description' => $product->seo_description,
                        'og_title' => $product->og_title,
                        'og_description' => $product->og_description,
                    ],
                    'old_merchant_json' => [
                        'merchant_title' => $product->merchant_title,
                        'merchant_description' => $product->merchant_description,
                        'google_product_category' => $product->google_product_category,
                        'product_type' => $product->product_type,
                    ],
                    'old_tags_json' => $product->tags->map->only(['id', 'name', 'slug'])->values()->all(),
                    'old_faq_json' => $product->faqs->map->only(['question', 'answer'])->values()->all(),
                    'created_by' => $actorId,
                ]);
                $versionId = $version->id;

                $updates = [];
                foreach ($fields as $field) {
                    if (array_key_exists($field, self::FIELD_MAP) && array_key_exists($field, $payload) && $payload[$field] !== null) {
                        $updates[self::FIELD_MAP[$field]] = $payload[$field];
                    }
                }
                if ($updates !== []) {
                    // Content approval must not rewrite Product freshness metadata.
                    // The content version/audit rows carry the apply history; Product
                    // technical and identity state, including updated_at, stays stable.
                    $timestamps = $product->timestamps;
                    $product->timestamps = false;
                    try {
                        $product->update($updates);
                    } finally {
                        $product->timestamps = $timestamps;
                    }
                }
                if (in_array('tags', $fields, true) && array_key_exists('tags', $payload)) {
                    $this->syncTags($product, (array) $payload['tags']);
                }
                if (in_array('faq', $fields, true) && array_key_exists('faq', $payload)) {
                    $this->syncFaq($product, (array) ($payload['faq'] ?? []));
                }

                if ($injectFailure) {
                    throw new RuntimeException('CONTROLLED_APPLY_FAILURE');
                }

                $afterHash = $this->contentHash($product->refresh());
                $draft->forceFill([
                    'approval_status' => 'APPLIED',
                    'applied_by' => $actorId,
                    'applied_at' => now(),
                    'field_status_json' => collect((array) $draft->field_status_json)
                        ->map(fn ($status, $field) => in_array((string) $field, $fields, true) ? 'APPLIED' : $status)
                        ->all(),
                ])->save();

                $item = $draft->job?->items()->where('draft_id', $draft->id)->lockForUpdate()->first();
                if ($item) {
                    $fieldStates = collect((array) $item->field_status_json)
                        ->map(fn ($status, $field) => in_array((string) $field, $fields, true) ? 'APPLIED' : $status)
                        ->all();
                    $item->forceFill([
                        'status' => 'completed',
                        'canonical_status' => 'DONE',
                        'status_reason' => 'APPLIED',
                        'field_status_json' => $fieldStates,
                        'finished_at' => now(),
                    ])->save();
                }

                if ($draft->job) {
                    $draft->job->forceFill([
                        'status' => 'completed',
                        'processed' => max((int) $draft->job->processed, (int) $draft->job->total),
                        'success' => max((int) $draft->job->success, 1),
                        'needs_review' => 0,
                        'finished_at' => now(),
                    ])->save();
                }

                $timestamps = $product->timestamps;
                $product->timestamps = false;
                try {
                    $product->forceFill(['ai_status' => 'applied', 'ai_last_run_at' => now()])->save();
                } finally {
                    $product->timestamps = $timestamps;
                }

                if (DB::getSchemaBuilder()->hasTable('ai_product_draft_apply_audits')) {
                    AiProductDraftApplyAudit::create([
                        'draft_id' => $draft->id,
                        'product_id' => $product->id,
                        'approved_by' => $draft->approved_by,
                        'approved_at' => $draft->approved_at,
                        'payload_hash' => $draft->approved_payload_hash,
                        'technical_context_hash' => $currentContext,
                        'fields_applied' => $fields,
                        'before_hash' => $beforeHash,
                        'after_hash' => $afterHash,
                        'result' => 'APPLIED',
                    ]);
                }
            });
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'NOOP_ALREADY_APPLIED') {
                return ['result' => 'NOOP_ALREADY_APPLIED', 'fields_applied' => $draft->approved_fields_json ?? [], 'before_hash' => '', 'after_hash' => null, 'version_id' => null];
            }
            throw $e;
        }

        return ['result' => 'APPLIED', 'fields_applied' => $fields, 'before_hash' => $beforeHash, 'after_hash' => $afterHash, 'version_id' => $versionId];
    }

    /**
     * Applies a pre-resolved, pre-approved draft list inside one outer transaction.
     * The caller owns the immutable allowlist; this method never discovers scope.
     */
    public function applyBatch(array $drafts, int $actorId, bool $injectFailure = false): array
    {
        return DB::transaction(function () use ($drafts, $actorId, $injectFailure): array {
            $results = [];
            foreach (array_values($drafts) as $index => $draft) {
                if (! $draft instanceof AiProductDraft) {
                    throw new RuntimeException('INVALID_BATCH_DRAFT');
                }
                $results[] = $this->apply($draft->refresh(), $actorId, false);
                if ($injectFailure && $index === 1) {
                    throw new RuntimeException('CONTROLLED_BATCH_FAILURE');
                }
            }

            return $results;
        });
    }

    public function contentHash(Product $product): string
    {
        $product->loadMissing(['tags', 'faqs']);

        return $this->payloadHash([
            'excerpt' => $product->short_description,
            'content' => $product->long_description,
            'seo' => [$product->seo_title, $product->seo_description, $product->og_title, $product->og_description],
            'merchant' => [$product->merchant_title, $product->merchant_description],
            'tags' => $product->tags->map->only(['id', 'name', 'slug'])->values()->all(),
            'faq' => $product->faqs->map->only(['question', 'answer'])->values()->all(),
        ]);
    }

    public function rollback(AiProductDraft $draft, User $actor, string $reason = '', ?string $confirmation = null): bool
    {
        app(BulkRuntimeAuthorizationService::class)->requireRollback($actor);
        if (app(SingleOperatorControlledRolloutPolicy::class)->active()) {
            app(SingleOperatorControlledRolloutPolicy::class)->assertAction($actor, 'ROLLBACK');
            app(SingleOperatorControlledRolloutPolicy::class)->assertExplicitRollbackConfirmation($reason, $confirmation, $this->productLabel($draft));
        }
        $versionId = AiProductContentVersion::where('product_id', $draft->product_id)->latest('id')->value('id');
        if (! $versionId) {
            return false;
        }
        app(AIProductContentSystem::class)->rollback($draft->product, $actor, $versionId);

        return true;
    }

    private function payload(AiProductDraft $draft): array
    {
        return is_array($draft->normalized_output_json) ? $draft->normalized_output_json : [];
    }

    private function approvedFields(array $payload): array
    {
        return array_values(array_filter(array_merge(array_keys(self::FIELD_MAP), self::PATCH_FIELDS), fn (string $field): bool => array_key_exists($field, $payload) && $payload[$field] !== null));
    }

    private function productLabel(AiProductDraft $draft): string
    {
        $product = $draft->product_id ? Product::query()->select(['id', 'model_code'])->find((int) $draft->product_id) : null;

        return ($product?->model_code ?: 'UNKNOWN').'#'.(int) ($draft->product_id ?: 0);
    }

    private function approvedFieldsForDraft(AiProductDraft $draft, array $payload): array
    {
        $fields = $this->approvedFields($payload);
        $scope = $draft->job?->config_json['retry_scope'] ?? data_get($draft->token_usage_json, 'patched_fields');
        if (is_array($scope) && $scope !== []) {
            $fields = array_values(array_intersect($fields, $scope));
        }
        $outputs = data_get($draft->job?->config_json, 'outputs');
        if (is_array($outputs)) {
            $requested = [];
            foreach (['content' => ['excerpt', 'content_html'], 'seo' => ['seo_title', 'meta_description'],
                'og' => ['og_title', 'og_description'], 'merchant' => ['merchant_title', 'merchant_description'],
                'tags' => ['tags'], 'faq' => ['faq']] as $group => $members) {
                if (filter_var($outputs[$group] ?? false, FILTER_VALIDATE_BOOL)) {
                    $requested = array_merge($requested, $members);
                }
            }
            $fields = array_values(array_intersect($fields, $requested));
        }

        return $fields;
    }

    private function identity(Product $product): array
    {
        return ['product_id' => $product->id, 'model_code' => $product->model_code, 'sku' => $product->sku, 'brand_id' => $product->brand_id, 'brand' => $product->brand?->name];
    }

    private function sameIdentity(array $left, array $right): bool
    {
        ksort($left);
        ksort($right);

        return $left === $right;
    }

    private function assertSafePayload(array $payload): void
    {
        $found = [];
        $walk = function (mixed $value, ?string $parent = null) use (&$walk, &$found): void {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $key => $child) {
                $key = is_string($key) ? Str::snake($key) : '';
                if (in_array($parent, ['governance_context', 'used_facts', 'fact_check', 'warnings', 'blocked_claims'], true)) {
                    continue;
                }
                if (in_array($key, self::FORBIDDEN, true)) {
                    $found[] = $key;
                }
                $walk($child, $key);
            }
        };
        $walk($payload);
        if ($found !== []) {
            throw new RuntimeException('FORBIDDEN_PRODUCT_FIELD: '.implode(', ', array_unique($found)));
        }
    }

    private function assertFactCheck(array $payload): void
    {
        $version = data_get($payload,'fact_check.policy_version');
        if ($version && ! hash_equals($version,app(\App\Services\AI\AiGuardPolicy::class)->factSnapshot()['version'])) {
            throw new RuntimeException('AI_FACT_POLICY_CHANGED_REVIEW_REQUIRED');
        }
        $blocked = $payload['blocked_claims'] ?? data_get($payload, 'fact_check.blocked_claims', []);
        if (! empty($blocked)) {
            throw new RuntimeException('FACT_CHECK_BLOCKED');
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        foreach (['CONTRADICTED', 'UNVERIFIED_PRODUCT_TECHNICAL_CLAIM', 'AMBIGUOUS_CAPACITY_CLAIM'] as $needle) {
            if (is_string($json) && str_contains($json, $needle)) {
                throw new RuntimeException('FACT_CHECK_BLOCKED: '.$needle);
            }
        }
    }

    private function syncTags(Product $product, array $tags): void
    {
        $ids = [];
        foreach ($tags as $tag) {
            $name = is_array($tag) ? ($tag['name'] ?? '') : (string) $tag;
            if ($name !== '') {
                $ids[] = Tag::firstOrCreate(['name' => trim($name)], ['slug' => Str::slug($name)])->id;
            }
        }
        if ($ids !== []) {
            $product->tags()->sync($ids);
        }
    }

    private function syncFaq(Product $product, array $faq): void
    {
        $product->faqs()->detach();
        foreach ($faq as $i => $item) {
            if (! is_array($item) || empty($item['question']) || empty($item['answer'])) {
                continue;
            }
            $faqModel = Faq::create(['question' => $item['question'], 'answer' => $item['answer'], 'group' => 'product', 'sort_order' => $i + 1, 'is_active' => true]);
            $product->faqs()->attach($faqModel->id, ['sort_order' => $i + 1]);
        }
    }
}
