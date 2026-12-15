<?php

namespace App\Services\AI;

use RuntimeException;

final class ArticleEvidenceValidator
{
    public function validate(string $text, array $context): array
    {
        $governance = app(AIContentGovernance::class);
        $context['policy_module'] = 'studio';
        $context['fact_policy_snapshot'] ??= app(AiGuardPolicy::class)->factSnapshot();
        $payload = ['content' => $text];
        $audit = $governance->validatePayload($payload, $context, ['content']);
        $text = $payload['content'];
        $removed = [];
        // An ambiguous capacity must never be published. Remove that sentence
        // and verify the remainder; contradictions are still hard failures.
        foreach ($audit['blocked_claims'] as $issue) {
            if (! str_starts_with($issue, 'ambiguous_capacity_claim:')) {
                continue;
            }
            $claim = explode(':', $issue, 2)[1] ?? '';
            if ($claim === '') {
                continue;
            }
            $patch = app(AIContentPatchService::class)->patchField($text,
                [['field' => 'content', 'claim' => $claim, 'suggested_action' => 'remove']], [], [], 'content');
            $text = $patch['patched_field_content'];
            $removed[] = 'unsafe_claim_omitted:'.$issue;
        }
        if ($text !== $payload['content']) {
            $payload['content'] = $text;
            $audit = $governance->validatePayload($payload, $context, ['content']);
            $text = $payload['content'];
        }
        if ($audit['blocked_claims'] !== []) {
            throw new RuntimeException('CONTENT_FACT_CHECK_BLOCKED:'.implode('|', $audit['blocked_claims']));
        }
        foreach ($audit['warnings'] as $warning) {
            if (! str_starts_with($warning, 'unverified_technical_claim:') && ! str_starts_with($warning, 'unverified_price_claim:')) {
                continue;
            }
            $claim = explode(':', $warning, 2)[1] ?? '';
            if ($claim === '') {
                continue;
            }
            $patch = app(AIContentPatchService::class)->patchField($text,
                [['field' => 'content', 'claim' => $claim, 'suggested_action' => 'remove']], [], [], 'content');
            $text = $patch['patched_field_content'];
            $removed[] = 'unverified_claim_removed:'.$claim;
        }
        if ($text !== $payload['content']) {
            $payload['content'] = $text;
            $audit = $governance->validatePayload($payload, $context, ['content']);
            $text = $payload['content'];
        }
        if ($audit['blocked_claims'] !== [] || collect($audit['warnings'])->contains(fn ($issue) => str_starts_with($issue, 'unverified_'))) {
            throw new RuntimeException('CONTENT_REQUIRED_CLAIM_EVIDENCE_MISSING');
        }

        return ['text' => $text, 'warnings' => array_values(array_unique(array_merge($removed, $audit['warnings'])))];
    }
}
