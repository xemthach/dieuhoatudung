<?php

namespace App\Services\AI;

use App\Enums\AIContentJobStatus;
use App\Models\AiContentJob;
use App\Models\AiProductDraft;
use App\Models\Product;
use App\Models\User;
use App\Services\Content\RichHtmlSanitizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Edits existing section drafts, with an optimistic hash before revalidation. */
final class ContentDraftEditor
{
    public function rewriteDraft(AiContentJob|AiProductDraft $draft, User $actor, string $sectionId, string $instruction, string $expectedHash, string $operationId): void
    {
        abort_unless($actor->is_active && ($draft instanceof AiContentJob
            ? $actor->can('post.edit') && $actor->can('ai_content_job.create') && $actor->can('ai_content_job.view')
            : $actor->can('product.ai_generate')), 403);
        if ($draft instanceof AiProductDraft) {
            $denial = app(SingleOperatorControlledRolloutPolicy::class)->denialFor($actor, 'GENERATE');
            if ($denial) {
                throw new RuntimeException($denial);
            }
        }
        $lock = Cache::lock('studio-draft-'.$draft->getTable().'-'.$draft->id, 180);
        if (! $lock->get()) {
            throw new RuntimeException('CONTENT_DRAFT_OPERATION_IN_PROGRESS');
        }
        try {
            $draft->refresh();
            if ($draft instanceof AiContentJob) {
                if (data_get($draft->input_payload, 'applied_at') || ! in_array($draft->status,
                    [AIContentJobStatus::Completed, AIContentJobStatus::CompletedVerified, AIContentJobStatus::CompletedWithWarnings, AIContentJobStatus::Reviewed], true)) {
                    throw new RuntimeException('CONTENT_DRAFT_NOT_EDITABLE');
                }
                $actualHash = hash('sha256', $draft->output_draft);
                $studio = data_get($draft->output_meta, 'studio');
            } else {
                if ($draft->applied_at || $draft->approval_status !== 'REVIEW_REQUIRED') {
                    throw new RuntimeException('CONTENT_DRAFT_NOT_EDITABLE');
                }
                $actualHash = hash('sha256', json_encode($draft->normalized_output_json));
                $studio = data_get($draft->token_usage_json, 'studio');
            }
            if (! hash_equals($expectedHash, $actualHash)) {
                throw new RuntimeException('CONTENT_DRAFT_STALE');
            }
            if (! $studio) {
                throw new RuntimeException('CONTENT_SECTIONS_UNAVAILABLE');
            }
            $this->assertEvidenceCurrent($studio);
            $rewritten = $this->regenerateSection(app(AIManager::class), $studio, $sectionId, $instruction, $operationId);
            $sections = $this->sections($studio);
            foreach ($sections as &$section) {
                if ($section['id'] === $sectionId) {
                    $section['html'] = $rewritten['section']['html'];
                }
            }
            unset($section);
            $draft instanceof AiContentJob ? $this->saveBlog($draft, $actor, $sections, $expectedHash, $rewritten['request'])
                : $this->saveProduct($draft, $actor, $sections, $expectedHash, $rewritten['request']);
        } finally {
            $lock->release();
        }
    }

    public function sections(array $studio): array
    {
        return array_map(fn ($section) => [
            'id' => $section['id'], 'heading' => $section['heading'], 'html' => $section['html'],
            'media_id' => $section['image']['media_id'] ?? null,
            'alt' => $section['image']['alt'] ?? '', 'caption' => $section['image']['caption'] ?? '',
        ], $studio['sections'] ?? []);
    }

    public function saveBlog(AiContentJob $job, User $actor, array $sections, string $expectedHash, ?array $request = null): AiContentJob
    {
        abort_unless($actor->is_active && $actor->can('post.edit') && $actor->can('ai_content_job.view'), 403);

        return DB::transaction(function () use ($job, $actor, $sections, $expectedHash, $request) {
            $job = AiContentJob::lockForUpdate()->findOrFail($job->id);
            if (data_get($job->input_payload, 'applied_at')) {
                throw new RuntimeException('CONTENT_ALREADY_APPLIED');
            }
            if (! in_array($job->status, [AIContentJobStatus::Completed, AIContentJobStatus::CompletedVerified, AIContentJobStatus::CompletedWithWarnings, AIContentJobStatus::Reviewed], true)) {
                throw new RuntimeException('CONTENT_DRAFT_NOT_EDITABLE');
            }
            if (! hash_equals($expectedHash, hash('sha256', $job->output_draft))) {
                throw new RuntimeException('CONTENT_DRAFT_STALE');
            }
            $studio = data_get($job->output_meta, 'studio');
            if (! $studio) {
                throw new RuntimeException('CONTENT_SECTIONS_UNAVAILABLE');
            }
            $studio = $this->rebuild($studio, $sections);
            $studio = $this->recordRequest($studio, $request);
            $job->update(['output_draft' => $studio['rendered_html'],
                'output_meta' => array_merge($job->output_meta, ['studio' => $studio]),
                'status' => AIContentJobStatus::CompletedWithWarnings, 'reviewed_by' => null]);
            app(AITechnicalLogger::class)->event('ai_blog', 'studio_draft_edited', 'Article sections edited.', [
                'actor_id' => $actor->id, 'section_ids' => array_column($sections, 'id'),
                'before_hash' => $expectedHash, 'after_hash' => hash('sha256', $job->output_draft),
            ], $job);

            return $job->fresh();
        });
    }

    public function saveProduct(AiProductDraft $draft, User $actor, array $sections, string $expectedHash, ?array $request = null): AiProductDraft
    {
        abort_unless($actor->is_active && $actor->can('product.ai_generate'), 403);
        $denial = app(SingleOperatorControlledRolloutPolicy::class)->denialFor($actor, 'GENERATE');
        if ($denial) {
            throw new RuntimeException($denial);
        }

        return DB::transaction(function () use ($draft, $actor, $sections, $expectedHash, $request) {
            $draft = AiProductDraft::lockForUpdate()->findOrFail($draft->id);
            if ($draft->applied_at || $draft->approval_status !== 'REVIEW_REQUIRED') {
                throw new RuntimeException('CONTENT_DRAFT_NOT_EDITABLE');
            }
            if (! hash_equals($expectedHash, hash('sha256', json_encode($draft->normalized_output_json)))) {
                throw new RuntimeException('CONTENT_DRAFT_STALE');
            }
            $studio = data_get($draft->token_usage_json, 'studio');
            if (! $studio) {
                throw new RuntimeException('CONTENT_SECTIONS_UNAVAILABLE');
            }
            $studio = $this->rebuild($studio, $sections);
            $studio = $this->recordRequest($studio, $request);
            $draft->update([
                'normalized_output_json' => array_merge($draft->normalized_output_json, ['content_html' => $studio['rendered_html']]),
                'token_usage_json' => array_merge($draft->token_usage_json, ['studio' => $studio]),
            ]);
            app(AITechnicalLogger::class)->event('ai_product', 'studio_draft_edited', 'Product content sections edited.', [
                'actor_id' => $actor->id, 'draft_id' => $draft->id, 'before_hash' => $expectedHash,
            ]);

            return $draft->fresh();
        });
    }

    public function regenerateSection(AIManager $manager, array $studio, string $sectionId, string $instruction, string $operationId): array
    {
        $section = collect($studio['sections'])->firstWhere('id', $sectionId);
        if (! $section) {
            throw new RuntimeException('CONTENT_SECTION_MISSING');
        }
        $task = ContentTask::normalize($studio['task']);
        $product = $section['product_id'] ? Product::findOrFail($section['product_id']) : null;
        $context = $this->context($product);
        $result = $manager->generate([
            'system' => 'Biên tập lại đúng một section. Chỉ dùng dữ kiện đã xác minh, bỏ claims thiếu nguồn. Không tạo ảnh hoặc link.',
            'prompt' => 'Trả JSON gồm html. '.$instruction,
            'input' => json_encode(['heading' => $section['heading'], 'existing_text' => strip_tags($section['html']),
                'context' => app(AIContentGovernance::class)->publicContext($context), 'style' => $task['style']], JSON_UNESCAPED_UNICODE),
            'max_tokens' => 3000,
        ], ['required_capabilities' => ['text', 'structured', 'rewrite'], 'routing_mode' => $task['routing_mode'],
            'provider_id' => $task['provider_id'], 'max_cost_usd' => $studio['budget_remaining_usd'] ?? null,
            'task_type' => 'content_section_rewrite', 'context_id' => $operationId, 'max_tokens' => 3000,
            'max_attempts' => 1, 'allow_fallback' => false, 'reuse_completed' => true, 'require_json' => true]);
        $body = Validator::make($result['json'], ['html' => ['required', 'string', 'max:80000']])->validate()['html'];
        $section['html'] = app(ArticleEvidenceValidator::class)->validate(app(RichHtmlSanitizer::class)->sanitize($body), $context)['text'];

        return ['section' => $section, 'request' => ['provider' => $result['provider'] ?? null, 'model' => $result['model'] ?? null,
            'tokens' => $result['tokens_used'] ?? 0, 'estimated_max_cost_usd' => data_get($result, 'routing.estimated_max_cost_usd')]];
    }

    private function rebuild(array $studio, array $input): array
    {
        $this->assertEvidenceCurrent($studio);
        $input = Validator::make(['sections' => $input], [
            'sections' => ['required', 'array', 'size:'.count($studio['sections'])],
            'sections.*.id' => ['required', 'string', 'distinct'],
            'sections.*.heading' => ['required', 'string', 'max:255'],
            'sections.*.html' => ['required', 'string', 'max:80000'],
            'sections.*.media_id' => ['present', 'nullable', 'integer'],
            'sections.*.alt' => ['nullable', 'string', 'max:255'],
            'sections.*.caption' => ['nullable', 'string', 'max:1000'],
        ])->validate()['sections'];
        $existing = collect($studio['sections'])->keyBy('id');
        $products = Product::whereKey($studio['task']['products'])->get();
        $mediaIds = array_values(array_filter(array_column($input, 'media_id')));
        $candidates = $mediaIds === [] ? [] : app(ContentMediaResolver::class)->candidates($products->all(), $mediaIds);
        $sections = [];
        foreach ($input as $edited) {
            $old = $existing->get($edited['id']);
            if (! $old) {
                throw new RuntimeException('CONTENT_SECTION_ID_CHANGED');
            }
            $product = $products->firstWhere('id', $old['product_id']);
            $context = $this->context($product);
            $heading = app(ArticleEvidenceValidator::class)->validate($edited['heading'], $context)['text'];
            $body = app(ArticleEvidenceValidator::class)->validate(app(ArticleComposer::class)->sanitizeText($edited['html']), $context)['text'];
            $image = null;
            if ($edited['media_id']) {
                $candidate = collect($candidates)->firstWhere('media_id', $edited['media_id']);
                if (! $candidate || $candidate['product_id'] !== $old['product_id']) {
                    throw new RuntimeException('CONTENT_IMAGE_PRODUCT_MISMATCH_OR_RIGHTS_MISSING');
                }
                $planned = collect($studio['outline']['sections'])->firstWhere('id', $old['id']);
                if ($planned['image_role'] !== $candidate['unit_role']) {
                    throw new RuntimeException('CONTENT_IMAGE_UNIT_ROLE_MISMATCH');
                }
                $image = $candidate;
                $image['alt'] = app(ArticleEvidenceValidator::class)->validate((string) ($edited['alt'] ?: $candidate['alt']), $context)['text'];
                $image['caption'] = app(ArticleEvidenceValidator::class)->validate((string) ($edited['caption'] ?: $candidate['caption']), $context)['text'];
            }
            $sections[] = array_merge($old, ['heading' => $heading, 'html' => $body, 'image' => $image, 'image_status' => $image ? 'selected' : 'none']);
        }
        $studio['sections'] = $sections;
        $studio['rendered_html'] = app(ArticleComposer::class)->serialize($sections);

        return $studio;
    }

    public function assertReadyForApply(array $studio, string $content): void
    {
        if (! hash_equals(hash('sha256', (string) ($studio['rendered_html'] ?? '')), hash('sha256', $content))) {
            throw new RuntimeException('CONTENT_STUDIO_PAYLOAD_CHANGED');
        }
        $current = $this->rebuild($studio, $this->sections($studio));
        if (! hash_equals(hash('sha256', $content), hash('sha256', $current['rendered_html']))) {
            throw new RuntimeException('CONTENT_MEDIA_OR_EVIDENCE_CHANGED_REVIEW_REQUIRED');
        }
    }

    private function assertEvidenceCurrent(array $studio): void
    {
        foreach ($studio['task']['products'] as $id) {
            $product = Product::find($id);
            $expected = $studio['evidence_hashes'][$id] ?? '';
            if (! $product || ! $expected || ! hash_equals($expected, app(ArticleComposer::class)->evidenceHash($product))) {
                throw new RuntimeException('CONTENT_PRODUCT_EVIDENCE_STALE:'.$id);
            }
        }
    }

    private function context(?Product $product): array
    {
        return $product ? app(AIContentGovernance::class)->buildProductContext($product, ['outputs' => ['content' => true]])
            : ['allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => [], 'calculation_rules' => []];
    }

    private function recordRequest(array $studio, ?array $request): array
    {
        if ($request !== null) {
            $studio['steps'][] = ['operation' => 'section_rewrite'] + $request;
            if (isset($studio['budget_remaining_usd'])) {
                if ($request['estimated_max_cost_usd'] === null) {
                    throw new RuntimeException('CONTENT_COST_UNKNOWN');
                }
                $studio['budget_remaining_usd'] = max(0, $studio['budget_remaining_usd'] - $request['estimated_max_cost_usd']);
            }
        }

        return $studio;
    }
}
