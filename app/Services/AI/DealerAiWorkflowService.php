<?php

namespace App\Services\AI;

use App\Enums\AIContentJobStatus;
use App\Jobs\GenerateDealerDraftJob;
use App\Models\AiContentJob;
use App\Models\AiProvider;
use App\Models\Dealer;
use App\Models\User;
use App\Services\Dealer\DealerOnboardingSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class DealerAiWorkflowService
{
    public const FIELDS = ['short_description', 'description', 'seo_title', 'seo_description'];

    public const SEO_FIELDS = ['seo_title', 'seo_description'];

    public function create(Dealer $dealer, User $actor, array $fields, string $mode = 'professional', string $tone = 'professional', string $template = 'default_v1', bool $research = false, array $routing = [], array $options = []): AiContentJob
    {
        abort_unless($actor->is_active && $actor->can('dealer.edit') && $actor->can('ai_content_job.create'), 403);
        if (! $dealer->exists || ! $dealer->getKey() || ! Dealer::whereKey($dealer->getKey())->exists()) {
            throw new \InvalidArgumentException('Lưu bản nháp Đại lý trước khi tạo nội dung AI.');
        }
        $onboarding = app(DealerOnboardingSettings::class);
        $template = $template ?: (string) $onboarding->get('ai_default_prompt');
        $tone = $tone ?: (string) $onboarding->get('ai_default_tone');
        $length = (string) ($options['length'] ?? $onboarding->get('ai_default_length'));
        $fields = $this->allowedFields($fields, $onboarding);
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
        if (! array_key_exists($length, config('ai-dealer.lengths'))) {
            throw new \InvalidArgumentException('Độ dài nội dung Đại lý không hợp lệ.');
        }
        $routing = Validator::make($routing + ['routing_mode' => 'auto', 'provider_id' => null, 'max_cost_usd' => null], [
            'routing_mode' => ['required', 'in:auto,preferred,manual'], 'provider_id' => ['nullable', 'required_unless:routing_mode,auto', 'integer', 'exists:ai_providers,id'],
            'max_cost_usd' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ])->validate();
        $researchStatus = $this->researchStatus($research);
        $payload = [
            'target_type' => Dealer::class, 'target_dealer_id' => $dealer->id,
            'requested_fields' => $fields, 'mode' => $mode, 'tone' => $tone,
            'prompt_template' => $template, 'length' => $length,
            'keywords' => trim((string) ($options['keywords'] ?? '')),
            'focus' => trim((string) ($options['focus'] ?? '')),
            'review_notes' => trim((string) ($options['review_notes'] ?? '')),
            'research_requested' => $research,
            'research_status' => $researchStatus,
            'context_hash' => $this->contextHash($dealer), 'created_by_permission' => 'dealer.edit',
            'routing' => $routing,
            'review_required' => (bool) $onboarding->get('ai_draft_review_required'),
            'review_required_source' => $onboarding->describe('ai_draft_review_required')['source'],
            'seo_enabled' => (bool) $onboarding->get('ai_generate_seo_enabled'),
        ];
        $job = AiContentJob::create([
            'topic' => $dealer->name, 'status' => AIContentJobStatus::Queued,
            'input_payload' => $payload, 'created_by' => $actor->id,
            'module' => 'ai_dealer', 'queue_name' => config('ai.governed_queue', 'ai_governed'),
        ]);
        GenerateDealerDraftJob::dispatch($job->id)->onQueue(config('ai.governed_queue', 'ai_governed'));
        app(AITechnicalLogger::class)->event('ai_dealer', 'draft_queued', 'Dealer AI draft queued.', [
            'dealer_id' => $dealer->id, 'actor_id' => $actor->id, 'fields' => $fields, 'research_status' => $researchStatus,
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
        $length = (string) ($payload['length'] ?? 'standard');
        $maxTokens = (int) (config('ai-dealer.lengths.'.$length.'.max_tokens') ?: 3500);
        $options = ['task_type' => 'dealer_content', 'context_id' => 'dealer-'.$dealer->id.'-job-'.$job->id,
            'required_capabilities' => ['text', 'structured'], 'require_json' => true, 'max_attempts' => 1, 'allow_fallback' => false, 'max_tokens' => $maxTokens];
        $options += (array) ($payload['routing'] ?? []);
        $options['reuse_completed'] = true;
        if (in_array($payload['mode'], ['rewrite', 'expand', 'summarize'], true)) {
            $options['required_capabilities'][] = 'rewrite';
        }
        if ($payload['mode'] === 'seo_local') {
            $options['required_capabilities'][] = 'seo';
        }
        $researchStatus = $this->researchStatus((bool) ($payload['research_requested'] ?? false));
        $provider = AiProvider::query()->where('status', 'active')->exists();
        if (! $provider && ($options['routing_mode'] ?? 'auto') !== 'auto') {
            throw new \RuntimeException('DEALER_AI_REQUESTED_MODEL_UNAVAILABLE');
        }
        $profile = $this->promptProfile((string) ($payload['prompt_template'] ?? 'default_v1'), (string) ($payload['tone'] ?? 'professional'), $length, $fields, $payload);
        $result = $provider ? $manager->generate([
            'system' => $profile['system'],
            'prompt' => $profile['prompt'],
            'input' => json_encode(['fields' => $fields, 'context' => $context, 'keywords' => $payload['keywords'] ?? '', 'focus' => $payload['focus'] ?? ''], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], $options) : ['json' => $this->fallback($dealer, $fields), 'provider' => 'local_template', 'model' => null, 'tokens_used' => 0];
        $generated = $this->normalize($result['json'] ?? [], $fields);
        $this->assertDistinctCopy($generated);
        $factAudit = $this->assertSafe($generated, $context, $fields);
        $generated = $this->normalize($generated, $fields);
        $this->assertDistinctCopy($generated);
        $job->refresh();
        if ($job->status === AIContentJobStatus::Cancelled) {
            return $job;
        }
        $snippets = [];
        foreach ($generated as $field => $value) {
            $snippets[$field] = Str::limit($value, 140, '…');
        }
        $job->update([
            'status' => AIContentJobStatus::CompletedWithWarnings,
            'output_draft' => json_encode($generated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'output_meta' => ['dealer_id' => $dealer->id, 'fields' => $fields, 'generated' => $generated, 'snippets' => $snippets, 'context' => $context,
                'context_hash' => $this->contextHash($dealer), 'prompt_version' => config('ai-dealer.version'),
                'template' => $payload['prompt_template'], 'length' => $length, 'tone' => $payload['tone'] ?? null,
                'keywords' => $payload['keywords'] ?? '', 'focus' => $payload['focus'] ?? '',
                'review_notes' => $payload['review_notes'] ?? '',
                'research' => ['status' => $researchStatus, 'evidence' => []],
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
            $this->assertSafe($generated, $this->context($dealer), $allowed);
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
            $this->assertDistinctCopy($generated);
            $this->assertSafe($generated, (array) data_get($job->output_meta, 'context', []), $fields);
            $meta = (array) $job->output_meta;
            unset($meta['approved_hash']);
            $meta['generated'] = $generated;
            $meta['snippets'] = collect($generated)->map(fn ($value) => Str::limit((string) $value, 140, '…'))->all();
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

    public function fieldOptions(?DealerOnboardingSettings $onboarding = null): array
    {
        $onboarding ??= app(DealerOnboardingSettings::class);
        $fields = config('ai-dealer.fields');
        if (! $onboarding->get('ai_generate_seo_enabled')) {
            $fields = Arr::except($fields, self::SEO_FIELDS);
        }

        return $fields;
    }

    private function allowedFields(array $fields, DealerOnboardingSettings $onboarding): array
    {
        $allowed = array_keys($this->fieldOptions($onboarding));

        return array_values(array_intersect($fields, $allowed, self::FIELDS));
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

    private function promptProfile(string $template, string $tone, string $length, array $fields, array $payload): array
    {
        $profile = (array) config('ai-dealer.prompt_profiles.'.$template, config('ai-dealer.prompt_profiles.default_v1'));
        $toneLine = (string) config('ai-dealer.tone_guidance.'.$tone, '');
        $lengthMeta = (array) config('ai-dealer.lengths.'.$length, []);
        $prompt = ($profile['user'] ?? '').' Mode='.($payload['mode'] ?? 'professional').'; tone='.$tone.'; length='.$length.'.'
            .' Văn phong: '.$toneLine
            .' Độ dài gợi ý short_description '.implode('-', $lengthMeta['short_chars'] ?? [120, 280]).' ký tự; description '.implode('-', $lengthMeta['body_chars'] ?? [500, 1400]).' ký tự.'
            .' Fields: '.implode(', ', $fields).'.'
            .($payload['keywords'] ?? '' ? ' Keywords nội bộ (không bịa địa danh): '.$payload['keywords'].'.' : '')
            .($payload['focus'] ?? '' ? ' Focus: '.$payload['focus'].'.' : '')
            .' Trả JSON object với đúng các khóa field.';

        return ['system' => (string) ($profile['system'] ?? ''), 'prompt' => $prompt];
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

    private function assertDistinctCopy(array $generated): void
    {
        if (! isset($generated['short_description'], $generated['description'])) {
            return;
        }
        $short = preg_replace('/\s+/u', ' ', Str::lower($generated['short_description']));
        $long = preg_replace('/\s+/u', ' ', Str::lower($generated['description']));
        if ($short === $long || str_contains($long, $short) && mb_strlen($long) < mb_strlen($short) + 40) {
            throw new \RuntimeException('DEALER_AI_DUPLICATE_LENGTH');
        }
    }

    private function assertSafe(array &$generated, array $context, array $fields): array
    {
        $policy = app(AiGuardPolicy::class);
        $snapshot = $context['fact_policy_snapshot'] ?? $policy->factSnapshot();
        $fields = array_values(array_intersect($fields, array_keys($generated), self::FIELDS));
        $before = $generated;
        $validationContext = [
            'policy_module' => 'dealer',
            'fact_policy_snapshot' => $snapshot,
            'allowed_facts' => [],
            'verified_fact_registry' => [],
            'missing_facts' => [],
        ];
        $governance = app(AIContentGovernance::class);
        $audit = $governance->validatePayload($generated, $validationContext, $fields);
        $blockedClaims = array_values(array_unique(array_map('strval', (array) ($audit['blocked_claims'] ?? []))));

        if ($blockedClaims !== []) {
            $affectedFieldsByIssue = $this->affectedFieldsByIssue($before, $fields, $validationContext, $blockedClaims, $governance);
            $affectedFields = [];
            foreach ($affectedFieldsByIssue as $issueFields) {
                $affectedFields = array_merge($affectedFields, $issueFields);
            }
            $affectedFields = array_values(array_unique($affectedFields !== [] ? $affectedFields : $fields));

            throw new DealerFactCheckBlockedException(
                $this->claimCodes($blockedClaims, $policy, $before),
                $affectedFields,
                $this->policyValidationErrors($blockedClaims, $affectedFieldsByIssue, $fields, $audit, $policy, $before),
                $audit,
            );
        }

        $emptyFields = array_values(array_filter(
            $fields,
            static fn (string $field): bool => blank($generated[$field] ?? null),
        ));
        if ($emptyFields !== []) {
            $rewriteClaims = collect((array) ($audit['rewrites'] ?? []))
                ->pluck('rule')
                ->filter()
                ->map('strval')
                ->all();
            $claims = array_values(array_unique(array_merge(
                $rewriteClaims,
                array_map(static fn (string $field): string => 'field_empty_after_auto_rewrite:'.$field, $emptyFields),
            )));
            throw new DealerFactCheckBlockedException(
                $claims,
                $emptyFields,
                array_map(static fn (string $field): array => [
                    'code' => 'content_structure_failed',
                    'field' => $field,
                    'reason' => 'field_empty_after_auto_rewrite',
                ], $emptyFields),
                $audit,
            );
        }

        $text = Str::ascii(Str::lower(implode(' ', array_map(
            static fn (string $field): string => (string) ($generated[$field] ?? ''),
            $fields,
        ))));
        foreach (['doc quyen', 'phan phoi doc quyen'] as $claim) {
            if (Str::contains($text, $claim)) {
                $affectedFields = $this->fieldsContaining($before, $fields, $claim);
                throw new DealerFactCheckBlockedException(
                    ['DEALER_UNVERIFIED_CLAIM'],
                    $affectedFields,
                    [['code' => 'policy_blocked', 'claim' => 'DEALER_UNVERIFIED_CLAIM', 'fields' => $affectedFields]],
                    $audit,
                );
            }
        }
        if (preg_match('/(?:\d+\s*nam\s*kinh nghiem|chung chi|chung nhan|duoc uy quyen|re nhat)/u', $text)) {
            $affectedFields = $this->fieldsMatching($before, $fields, static fn (string $value): bool => (bool) preg_match(
                '/(?:\d+\s*nam\s*kinh nghiem|chung chi|chung nhan|duoc uy quyen|re nhat)/u',
                $value,
            ));
            throw new DealerFactCheckBlockedException(
                ['DEALER_UNVERIFIED_BUSINESS_CLAIM'],
                $affectedFields,
                [['code' => 'policy_blocked', 'claim' => 'DEALER_UNVERIFIED_BUSINESS_CLAIM', 'fields' => $affectedFields]],
                $audit,
            );
        }
        $source = Str::ascii(Str::lower(json_encode(Arr::except($context, ['fact_policy_snapshot']), JSON_UNESCAPED_UNICODE)));
        $numericText = $text;
        foreach (['warranty' => '/bao hanh\s*\d+\s*(?:nam|thang)/u', 'price' => '/\d[\d.,]*\s*(?:vnd|vnd|dong|d)\b/u'] as $rule => $pattern) {
            $mode = $policy->fact($rule, 'dealer', $snapshot)['mode'];
            if ($mode !== 'BLOCK') {
                $numericText = preg_replace($pattern, '', $numericText) ?? $numericText;
            }
        }
        preg_match_all('/\d[\d.,\s-]*\d|\d/u', $numericText, $numbers);
        foreach ($numbers[0] as $number) {
            $normalizedNumber = preg_replace('/\s+/', '', $number);
            if (! str_contains(preg_replace('/\s+/', '', $source), $normalizedNumber)) {
                $affectedFields = $this->fieldsContaining($before, $fields, $number);
                throw new DealerFactCheckBlockedException(
                    ['DEALER_UNVERIFIED_NUMERIC_CLAIM'],
                    $affectedFields,
                    [['code' => 'policy_blocked', 'claim' => 'DEALER_UNVERIFIED_NUMERIC_CLAIM', 'fields' => $affectedFields]],
                    $audit,
                );
            }
        }

        return $audit;
    }

    /** @return array<string, list<string>> */
    private function affectedFieldsByIssue(array $generated, array $fields, array $context, array $blockedClaims, AIContentGovernance $governance): array
    {
        $policy = app(AiGuardPolicy::class);
        $rules = [];
        foreach ($blockedClaims as $issue) {
            $rule = $policy->ruleForIssue($issue, implode(' ', array_map('strval', $generated)));
            $rules[$issue] = $rule;
        }

        $affected = array_fill_keys($blockedClaims, []);
        foreach ($fields as $field) {
            $value = (string) ($generated[$field] ?? '');
            $fieldAudit = $governance->validateText($value, $context);
            foreach ((array) ($fieldAudit['policy_decisions'] ?? []) as $decision) {
                if (($decision['disposition'] ?? null) !== 'BLOCK') {
                    continue;
                }
                foreach ($blockedClaims as $issue) {
                    if (($decision['issue'] ?? null) === $issue
                        || ($rules[$issue] !== null && ($decision['rule'] ?? null) === $rules[$issue])) {
                        $affected[$issue][] = $field;
                    }
                }
            }
        }

        foreach ($affected as $issue => $issueFields) {
            $affected[$issue] = array_values(array_unique($issueFields !== [] ? $issueFields : $fields));
        }

        return $affected;
    }

    private function claimCodes(array $issues, AiGuardPolicy $policy, array $generated): array
    {
        return array_values(array_unique(array_map(
            static function (string $issue) use ($policy, $generated): string {
                return $policy->ruleForIssue($issue, implode(' ', array_map('strval', $generated))) ?? $issue;
            },
            $issues,
        )));
    }

    private function policyValidationErrors(array $issues, array $affectedFieldsByIssue, array $fallbackFields, array $audit, AiGuardPolicy $policy, array $generated): array
    {
        return array_map(static function (string $issue) use ($affectedFieldsByIssue, $fallbackFields, $audit, $policy, $generated): array {
            $rule = $policy->ruleForIssue($issue, implode(' ', array_map('strval', $generated)));
            $decision = collect((array) ($audit['policy_decisions'] ?? []))->first(
                static fn (array $item): bool => ($item['issue'] ?? null) === $issue,
            );

            return [
                'code' => 'policy_blocked',
                'issue' => $issue,
                'rule' => $decision['rule'] ?? $rule,
                'disposition' => $decision['disposition'] ?? 'BLOCK',
                'fields' => array_values(array_unique($affectedFieldsByIssue[$issue] ?? $fallbackFields)),
            ];
        }, $issues);
    }

    private function fieldsContaining(array $generated, array $fields, string $needle): array
    {
        $needle = Str::ascii(Str::lower($needle));

        return $this->fieldsMatching($generated, $fields, static fn (string $value): bool => Str::contains(
            Str::ascii(Str::lower($value)),
            $needle,
        ));
    }

    private function fieldsMatching(array $generated, array $fields, \Closure $matcher): array
    {
        $matched = array_values(array_filter($fields, static fn (string $field): bool => $matcher((string) ($generated[$field] ?? ''))));

        return $matched !== [] ? $matched : $fields;
    }

    private function researchStatus(bool $requested): string
    {
        if (! $requested) {
            return 'not_requested';
        }
        $supports = AiProvider::query()->where('status', 'active')->get()->contains(function ($provider) {
            return app(ProviderCapabilities::class)->supports($provider, ['research']);
        });

        return $supports ? 'BLOCKED_UNSUPPORTED_CAPABILITY' : 'NOT_CONFIGURED_OPTIONAL';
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
