<?php

namespace App\Services\AI;

use App\Models\AiProvider;

final class ProviderCapabilities
{
    public const LABELS = [
        'text' => 'Tạo văn bản', 'long_form' => 'Bài viết dài', 'structured' => 'JSON có cấu trúc',
        'rewrite' => 'Biên tập nội dung', 'seo' => 'SEO', 'vision' => 'Hiểu hình ảnh',
        'image_generation' => 'Tạo ảnh', 'image_editing' => 'Chỉnh sửa ảnh', 'research' => 'Nghiên cứu web',
        'extraction' => 'Trích dữ kiện',
    ];

    public function supports(AiProvider $provider, array $required): bool
    {
        $capabilities = $provider->capabilities_json;
        if ($capabilities === null) {
            $capabilities = ['text', 'long_form', 'rewrite', 'seo'];
            if ($provider->supports_json_mode) {
                $capabilities[] = 'structured';
            }
        }
        if (! is_array($capabilities)) {
            return false;
        }
        // Only implemented transports can advertise these operations.
        if (! in_array($provider->provider, ['openai', 'custom'], true)) {
            $capabilities = array_diff($capabilities, ['image_generation']);
        }
        $capabilities = array_diff($capabilities, ['vision', 'image_editing', 'research']);

        return array_diff($required, $capabilities) === [];
    }

    public function eligible(AiProvider $provider, array $context): bool
    {
        if (! $this->supports($provider, (array) ($context['required_capabilities'] ?? []))) {
            return false;
        }
        if (in_array($provider->id, (array) ($context['exclude_provider_ids'] ?? []), true)) {
            return false;
        }
        if (($context['routing_mode'] ?? 'auto') === 'manual' && $provider->id !== (int) ($context['provider_id'] ?? 0)) {
            return false;
        }
        $policy = $provider->routing_config_json ?? [];
        if (isset($policy['context_tokens']) && ($context['estimated_input_tokens'] ?? 0) + ($context['max_tokens'] ?? 0) > $policy['context_tokens']) {
            return false;
        }
        if (isset($context['max_cost_usd'])) {
            $estimate = $this->estimate($provider, $context);
            if ($estimate === null || $estimate > (float) $context['max_cost_usd']) {
                return false;
            }
        }

        return true;
    }

    public function estimate(AiProvider $provider, array $context): ?float
    {
        $pricing = $provider->routing_config_json ?? [];
        if (in_array('image_generation', $context['required_capabilities'] ?? [], true)) {
            return $this->validPrice($pricing['image_price_usd'] ?? null) ? (float) $pricing['image_price_usd'] : null;
        }
        if (! $this->validPrice($pricing['input_per_million'] ?? null) || ! $this->validPrice($pricing['output_per_million'] ?? null)) {
            return null;
        }

        return (($context['estimated_input_tokens'] ?? 0) * $pricing['input_per_million']
            + ($context['max_tokens'] ?? 0) * $pricing['output_per_million']) / 1000000;
    }

    private function validPrice(mixed $price): bool
    {
        return is_numeric($price) && is_finite((float) $price) && (float) $price >= 0;
    }
}
