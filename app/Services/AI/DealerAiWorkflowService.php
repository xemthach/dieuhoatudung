<?php

namespace App\Services\AI;

use App\Enums\AIContentJobStatus;
use App\Jobs\GenerateDealerDraftJob;
use App\Models\AiContentJob;
use App\Models\AiProvider;
use App\Models\Dealer;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class DealerAiWorkflowService
{
    public const FIELDS = ['short_description', 'description', 'seo_title', 'seo_description'];

    public function create(Dealer $dealer, User $actor, array $fields, string $mode = 'professional', string $tone = 'professional', string $template = 'default_v1', bool $research = false, array $routing = []): AiContentJob
    {
        abort_unless($actor->is_active && $actor->can('dealer.edit') && $actor->can('ai_content_job.create'), 403);
        $fields = array_values(array_intersect($fields, self::FIELDS));
        if ($fields === []) {
            throw new \InvalidArgumentException('Chọn ít nhất một trường nội dung Đại lý.');
        }
        if (! array_key_exists($mode, config('ai-dealer.types'))) {
            throw new \InvalidArgumentException('Chế độ nội dung Đại lý không hợp lệ.');
        }
        if (! array_key_exists($tone, config('ai-dealer.tones'))) {
            throw new \InvalidArgumentException('Văn phong Đại lý không hợp lệ.');
        }
        if (! array_key_exists($template, config('ai-dealer.prompt_templates'))) {
            throw new \InvalidArgumentException('Prompt template không hợp lệ.');
        }
        $routing = Validator::make($routing + ['routing_mode' => 'auto', 'provider_id' => null, 'max_cost_usd' => null], [
            'routing_mode' => ['required', 'in:auto,preferred,manual'], 'provider_id' => ['nullable', 'required_unless:routing_mode,auto', 'integer', 'exists:ai_providers,id'],
            'max_cost_usd' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ])->validate();
        $payload = [
            'target_type' => Dealer::class, 'target_dealer_id' => $dealer->id,
            'requested_fields' => $fields, 'mode' => $mode, 'tone' => $tone,
            'prompt_template' => $template, 'research_requested' => $research,
            'research_status' => $research ? 'NOT_CONFIGURED_OPTIONAL' : 'not_requested',
            'context_hash' => $this->contextHash($dealer), 'created_by_permission' => 'dealer.edit',
            'routing' => $routing,
        ];
        $job = AiContentJob::create([
            'topic' => $dealer->name, 'status' => AIContentJobStatus::Queued,
            'input_payload' => $payload, 'created_by' => $actor->id,
            'module' => 'ai_dealer', 'queue_name' => config('ai.governed_queue', 'ai_governed'),
        ]);
        GenerateDealerDraftJob::dispatch($job->id)->onQueue(config('ai.governed_queue', 'ai_governed'));
        app(AITechnicalLogger::class)->event('ai_dealer', 'draft_queued', 'Dealer AI draft queued.', [
            'dealer_id' => $dealer->id, 'actor_id' => $actor->id, 'fields' => $fields, 'research_status' => $payload['research_status'],
        ], $job);

        return $job;
    }

    public function generate(AiContentJob $job, AIManager $manager): AiContentJob
    {
        $this->assertDealerJob($job);
        $actor = User::find($job->created_by);
        abort_unless($actor?->is_active && $actor->can('dealer.edit') && $actor->can('ai_content_job.create'), 403);
        $payload = (array) $job->input_payload;
        $dealer = Dealer::with(['province', 'ward', 'brands', 'categories', 'services'])->findOrFail((int) ($payload['target_dealer_id'] ?? 0));
        $fields = array_values(array_intersect((array) ($payload['requested_fields'] ?? []), self::FIELDS));
        if ($fields === []) {
            throw new \RuntimeException('DEALER_AI_FIELDS_EMPTY');
        }
        $context = $this->context($dealer);
        $context['fact_policy_snapshot'] = app(AiGuardPolicy::class)->factSnapshot();
        if (! hash_equals((string) ($payload['context_hash'] ?? ''), $this->contextHash($dealer))) {
            throw new \RuntimeException('DEALER_AI_DRAFT_STALE');
        }
        $options = ['task_type' => 'dealer_content', 'context_id' => 'dealer-'.$dealer->id.'-job-'.$job->id,
            'required_capabilities' => ['text', 'structured'], 'require_json' => true, 'max_attempts' => 1, 'allow_fallback' => false, 'max_tokens' => 3500];
        $options += (array) ($payload['routing'] ?? []);
        $options['reuse_completed'] = true;
        if (in_array($payload['mode'], ['rewrite', 'expand', 'summarize'], true)) {
            $options['required_capabilities'][] = 'rewrite';
        }
        if ($payload['mode'] === 'seo_local') {
            $options['required_capabilities'][] = 'seo';
        }
        $provider = AiProvider::query()->where('status', 'active')->exists();
        if (! $provider && ($options['routing_mode'] ?? 'auto') !== 'auto') {
            throw new \RuntimeException('DEALER_AI_REQUESTED_MODEL_UNAVAILABLE');
        }
        $result = $provider ? $manager->generate([
            'system' => 'Bạn là biên tập viên nội dung Đại lý HVAC. Chỉ dùng VERIFIED_INTERNAL_CONTEXT, không tuyên bố chính hãng/độc quyền/tốt nhất/bảo hành nếu không có bằng chứng. Trả JSON.',
            'prompt' => 'Tạo các field được yêu cầu: '.implode(', ', $fields).'. Mode='.$payload['mode'].'; tone='.$payload['tone'].'; template='.$payload['prompt_template'].'.',
            'input' => json_encode(['fields' => $fields, 'context' => $context], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], $options) : ['json' => $this->fallback($dealer, $fields), 'provider' => 'local_template', 'model' => null, 'tokens_used' => 0];
        $generated = $this->normalize($result['json'] ?? [], $fields);
        $factAudit = $this->assertSafe($generated, $context);
        $job->refresh();
        if ($job->status === AIContentJobStatus::Cancelled) {
            return $job;
        }
        $job->update([
            'status' => AIContentJobStatus::CompletedWithWarnings, 'output_draft' => json_encode($generated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'output_meta' => ['dealer_id' => $dealer->id, 'fields' => $fields, 'generated' => $generated, 'context' => $context,
                'context_hash' => $this->contextHash($dealer), 'prompt_version' => config('ai-dealer.version'),
                'template' => $payload['prompt_template'], 'research' => ['status' => $payload['research_status'] ?? 'not_requested'],
                'fact_check' => $factAudit,
                'source_type' => $provider ? 'ai_editorial_suggestion' : 'internal_template',
                'provider' => $result['provider'] ?? null, 'model' => $result['model'] ?? null, 'tokens_used' => $result['tokens_used'] ?? 0],
            'provider' => $result['provider'] ?? null, 'model' => $result['model'] ?? null,
            'finished_at' => now(), 'error_message' => null,
        ]);
        app(AITechnicalLogger::class)->event('ai_dealer', 'draft_completed', 'Dealer AI draft completed.', [
            'dealer_id' => $dealer->id, 'fields' => $fields, 'provider' => $result['provider'] ?? null,
        ], $job);

        return $job->refresh();
    }

    public function approve(AiContentJob $job, User $actor): AiContentJob
    {
        abort_unless($actor->is_active && $actor->can('dealer.edit') && $actor->can('ai_content_job.view'), 403);
        $expectedHash = $this->draftHash($job);

        return DB::transaction(function () use ($job, $actor, $expectedHash) {
            $job = AiContentJob::lockForUpdate()->findOrFail($job->id);
            if (! hash_equals($expectedHash, $this->draftHash($job))) {
                throw new \RuntimeException('DEALER_AI_DRAFT_STALE');
            }
            $this->assertDealerJob($job);
            if (! in_array($job->status, [AIContentJobStatus::Completed, AIContentJobStatus::CompletedVerified, AIContentJobStatus::CompletedWithWarnings], true)) {
                throw new \RuntimeException('DEALER_AI_DRAFT_NOT_REVIEWABLE');
            }
            $meta = (array) $job->output_meta;
            $meta['approved_hash'] = $this->draftHash($job);
            $job->update(['status' => AIContentJobStatus::Reviewed, 'reviewed_by' => $actor->id, 'output_meta' => $meta]);
            app(AITechnicalLogger::class)->event('ai_dealer', 'draft_reviewed', 'Dealer AI draft reviewed.', ['actor_id' => $actor->id], $job);

            return $job->refresh();
        });
    }

    public function apply(AiContentJob $job, User $actor, array $fields): AiContentJob
    {
        abort_unless($actor->is_active && $actor->can('dealer.edit') && $actor->can('ai_content_job.view'), 403);

        return DB::transaction(function () use ($job, $actor, $fields) {
            $job = AiContentJob::lockForUpdate()->findOrFail($job->id);
            $this->assertDealerJob($job);
            if (filled(data_get($job->input_payload, 'applied_at'))) {
                throw new \RuntimeException('DEALER_AI_ALREADY_APPLIED');
            }
            if ($job->status !== AIContentJobStatus::Reviewed) {
                throw new \RuntimeException('DEALER_AI_APPROVAL_REQUIRED');
            }
            if (! hash_equals((string) data_get($job->output_meta, 'approved_hash'), $this->draftHash($job))) {
                throw new \RuntimeException('DEALER_AI_APPROVED_PAYLOAD_CHANGED');
            }
            $dealer = Dealer::lockForUpdate()->findOrFail((int) $job->input_payload['target_dealer_id']);
            if (! hash_equals((string) data_get($job->output_meta, 'context_hash'), $this->contextHash($dealer))) {
                throw new \RuntimeException('DEALER_AI_DRAFT_STALE');
            }
            $allowed = array_values(array_intersect($fields, (array) data_get($job->output_meta, 'fields', []), self::FIELDS));
            if ($allowed === []) {
                throw new \RuntimeException('DEALER_AI_NO_APPROVED_FIELDS');
            }
            $generated = (array) data_get($job->output_meta, 'generated', []);
            $this->assertSafe($generated, $this->context($dealer));
            $changes = [];
            foreach ($allowed as $field) {
                if (array_key_exists($field, $generated)) {
                    $changes[$field] = $generated[$field];
                }
            }
            $before = $dealer->only($allowed);
            $dealer->update($changes);
            $job->update(['input_payload' => array_merge((array) $job->input_payload, ['applied_at' => now()->toIso8601String(), 'applied_by' => $actor->id, 'applied_fields' => $allowed]),
                'output_meta' => array_merge((array) $job->output_meta, ['applied_fields' => $allowed, 'before' => $before])]);
            app(AITechnicalLogger::class)->event('ai_dealer', 'draft_applied', 'Dealer AI content applied.', ['dealer_id' => $dealer->id, 'actor_id' => $actor->id, 'fields' => $allowed], $job);

            return $job->refresh();
        });
    }

    public function latest(Dealer $dealer): ?AiContentJob
    {
        return AiContentJob::where('input_payload->target_dealer_id', $dealer->id)->latest('id')->first();
    }

    public function edit(AiContentJob $job, User $actor, array $content): AiContentJob
    {
        abort_unless($actor->is_active && $actor->can('dealer.edit') && $actor->can('ai_content_job.view'), 403);

        $expectedHash = $this->draftHash($job);

        return DB::transaction(function () use ($job, $actor, $content, $expectedHash) {
            $job = AiContentJob::lockForUpdate()->findOrFail($job->id);
            if (! hash_equals($expectedHash, $this->draftHash($job))) {
                throw new \RuntimeException('DEALER_AI_DRAFT_STALE');
            }
            $this->assertDealerJob($job);
            if (data_get($job->input_payload, 'applied_at') || ! in_array($job->status->value, ['completed', 'completed_verified', 'completed_with_warnings', 'reviewed'], true)) {
                throw new \RuntimeException('DEALER_AI_DRAFT_NOT_EDITABLE');
            }
            $fields = array_intersect((array) data_get($job->output_meta, 'fields', []), self::FIELDS);
            $generated = $this->normalize($content, $fields);
            $this->assertSafe($generated, (array) data_get($job->output_meta, 'context', []));
            $meta = (array) $job->output_meta;
            unset($meta['approved_hash']);
            $meta['generated'] = $generated;
            $job->update(['status' => AIContentJobStatus::CompletedWithWarnings, 'reviewed_by' => null,
                'output_meta' => $meta, 'output_draft' => json_encode($generated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            app(AITechnicalLogger::class)->event('ai_dealer', 'draft_edited', 'Dealer content draft edited.', ['actor_id' => $actor->id, 'fields' => $fields], $job);

            return $job;
        });
    }

    public function reject(AiContentJob $job, User $actor, string $reason): void
    {
        abort_unless($actor->is_active && $actor->can('dealer.edit') && $actor->can('ai_content_job.view'), 403);
        $this->assertDealerJob($job);
        if (data_get($job->input_payload, 'applied_at') || trim($reason) === '') {
            throw new \RuntimeException('DEALER_AI_REJECTION_INVALID');
        }
        $job->update(['status' => AIContentJobStatus::Cancelled, 'reviewed_by' => $actor->id]);
        app(AITechnicalLogger::class)->event('ai_dealer', 'draft_rejected', 'Dealer draft rejected.', ['actor_id' => $actor->id, 'reason' => $reason], $job);
    }

    public function contextHash(Dealer $dealer): string
    {
        return hash('sha256', json_encode($this->context($dealer), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function context(Dealer $dealer): array
    {
        $dealer->load(['province', 'ward', 'brands', 'categories', 'services']);

        return ['dealer_id' => $dealer->id, 'code' => $dealer->code, 'name' => $dealer->name, 'slug' => $dealer->slug,
            'address' => $dealer->full_address, 'phone' => $dealer->phone, 'hotline' => $dealer->hotline, 'email' => $dealer->email,
            'website' => $dealer->website, 'short_description' => $dealer->short_description, 'description' => $dealer->description,
            'seo_title' => $dealer->seo_title, 'seo_description' => $dealer->seo_description,
            'brands' => $dealer->brands->sortBy('id')->pluck('name')->values()->all(), 'categories' => $dealer->categories->sortBy('id')->pluck('name')->values()->all(),
            'services' => $dealer->services->sortBy('id')->pluck('name')->values()->all()];
    }

    private function fallback(Dealer $dealer, array $fields): array
    {
        $context = $this->context($dealer);
        $services = implode(', ', $context['services']);
        $short = "{$dealer->name} cung cấp dịch vụ điều hòa tại {$context['address']}. Liên hệ để được tư vấn theo nhu cầu thực tế.";
        $long = "{$dealer->name} hỗ trợ tư vấn và dịch vụ điều hòa theo nhu cầu thực tế của công trình.\nĐịa chỉ: {$context['address']}. Vui lòng liên hệ để khảo sát và nhận tư vấn phù hợp.";

        return array_filter(['short_description' => $short, 'description' => $long,
            'seo_title' => Str::limit($dealer->name.' - Đại lý điều hòa', 60, ''),
            'seo_description' => Str::limit($dealer->name.' tại '.$context['address'].($services ? '. Dịch vụ: '.$services : ''), 155, '')], fn ($v, $k) => in_array($k, $fields, true), ARRAY_FILTER_USE_BOTH);
    }

    private function normalize(array $generated, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (! is_string($generated[$field] ?? null) || blank($generated[$field])) {
                throw new \RuntimeException('DEALER_AI_REQUESTED_FIELD_MISSING:'.$field);
            }
            $out[$field] = trim(strip_tags($generated[$field]));
            $max = match ($field) {
                'seo_title' => 255, 'short_description', 'seo_description' => 1000, default => 1000000
            };
            if (mb_strlen($out[$field]) > $max) {
                throw new \RuntimeException('DEALER_AI_FIELD_TOO_LONG:'.$field);
            }
        }
        if ($out === []) {
            throw new \RuntimeException('DEALER_AI_EMPTY_OUTPUT');
        }

        return $out;
    }

    private function assertSafe(array &$generated, array $context): array
    {
        $policy = app(AiGuardPolicy::class);
        $snapshot = $context['fact_policy_snapshot'] ?? $policy->factSnapshot();
        $audit = app(AIContentGovernance::class)->validatePayload($generated,
            ['policy_module' => 'dealer', 'fact_policy_snapshot' => $snapshot, 'allowed_facts' => [], 'verified_fact_registry' => [], 'missing_facts' => []], array_keys($generated));
        if ($audit['blocked_claims'] !== []) {
            throw new \RuntimeException('DEALER_FACT_CHECK_BLOCKED:'.implode('|', $audit['blocked_claims']));
        }
        $text = Str::ascii(Str::lower(implode(' ', $generated)));
        foreach (['chinh hang', 'doc quyen', 'tot nhat', 'bao hanh chinh hang', 'phan phoi doc quyen'] as $claim) {
            $rule = match ($claim) {
                'chinh hang' => 'chinh_hang', 'tot nhat' => 'tot_nhat', 'bao hanh chinh hang' => 'warranty', default => null
            };
            if ($rule) {
                continue;
            }
            if (Str::contains($text, $claim)) {
                throw new \RuntimeException('DEALER_UNVERIFIED_CLAIM');
            }
        }
        if (preg_match('/(?:\d+\s*nam\s*kinh nghiem|chung chi|chung nhan|duoc uy quyen|re nhat)/u', $text)) {
            throw new \RuntimeException('DEALER_UNVERIFIED_BUSINESS_CLAIM');
        }
        $source = Str::ascii(Str::lower(json_encode(Arr::except($context, ['fact_policy_snapshot']), JSON_UNESCAPED_UNICODE)));
        $numericText = $text;
        foreach (['warranty' => '/bao hanh\s*\d+\s*(?:nam|thang)/u', 'price' => '/\d[\d.,]*\s*(?:vnd|vnd|dong|d)\b/u'] as $rule => $pattern) {
            if ($policy->fact($rule, 'dealer', $snapshot)['mode'] !== 'BLOCK') {
                $numericText = preg_replace($pattern, '', $numericText) ?? $numericText;
            }
        }
        preg_match_all('/\d[\d.,\s-]*\d|\d/u', $numericText, $numbers);
        foreach ($numbers[0] as $number) {
            if (! str_contains(preg_replace('/\s+/', '', $source), preg_replace('/\s+/', '', $number))) {
                throw new \RuntimeException('DEALER_UNVERIFIED_NUMERIC_CLAIM');
            }
        }

        return $audit;
    }

    private function assertDealerJob(AiContentJob $job): void
    {
        if (data_get($job->input_payload, 'target_type') !== Dealer::class || ! data_get($job->input_payload, 'target_dealer_id')) {
            throw new \RuntimeException('DEALER_AI_TARGET_INVALID');
        }
    }

    public function draftHash(AiContentJob $job): string
    {
        $value = [data_get($job->output_meta, 'generated'), data_get($job->output_meta, 'fields'), data_get($job->output_meta, 'context_hash')];

        return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
