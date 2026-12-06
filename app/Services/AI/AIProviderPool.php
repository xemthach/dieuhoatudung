<?php

namespace App\Services\AI;

use App\Models\AiProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class AIProviderPool
{
    /**
     * Get active providers, excluding those currently rate-limited.
     */
    public function getAvailableProviders(string $priority = 'primary'): Collection
    {
        $this->resetUsageWindows();

        return AiProvider::where('status', 'active')
            ->where('priority', $priority)
            ->where(function ($q) {
                $q->whereNull('rate_limited_until')
                    ->orWhere('rate_limited_until', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('daily_limit')
                    ->orWhereColumn('daily_used', '<', 'daily_limit');
            })
            ->where(function ($q) {
                $q->whereNull('minute_limit')
                    ->orWhereColumn('minute_used', '<', 'minute_limit');
            })
            ->orderBy('id', 'asc')
            ->get();
    }

    public function hasAvailableProviders(): bool
    {
        return $this->getAvailableProviders('primary')->isNotEmpty()
            || $this->getAvailableProviders('fallback')->isNotEmpty();
    }

    /**
     * Select a provider using Weighted Round-Robin strategy.
     */
    public function selectProvider(?string $taskType = null, array $context = []): ?AiProvider
    {
        if (in_array($context['routing_mode'] ?? '', ['preferred', 'manual'], true)) {
            $preferred = $this->getAvailableProviders('primary')->concat($this->getAvailableProviders('fallback'))
                ->first(fn (AiProvider $provider) => $provider->id === (int) ($context['provider_id'] ?? 0)
                    && app(ProviderCapabilities::class)->eligible($provider, $context));
            if ($preferred) {
                return $preferred;
            }
        }
        // 1. Try Primary
        $primaryProviders = $this->getAvailableProviders('primary');
        $primaryProviders = $this->filterForTask($primaryProviders, $context);
        if ($primaryProviders->isNotEmpty()) {
            return $this->applyWeightedRoundRobin($primaryProviders, 'primary');
        }

        // 2. Fallback to Fallback
        $fallbackProviders = $this->getAvailableProviders('fallback');
        $fallbackProviders = $this->filterForTask($fallbackProviders, $context);
        if ($fallbackProviders->isNotEmpty()) {
            return $this->applyWeightedRoundRobin($fallbackProviders, 'fallback');
        }

        return null;
    }

    private function filterForTask(Collection $providers, array $context): Collection
    {
        $providers = $providers->filter(fn (AiProvider $provider) => app(ProviderCapabilities::class)->eligible($provider, $context));
        if (in_array($context['routing_mode'] ?? '', ['manual', 'preferred'], true)) {
            $preferred = $providers->where('id', (int) ($context['provider_id'] ?? 0));
            if ($preferred->isNotEmpty()) {
                return $preferred;
            }
        }

        return $providers->values();
    }

    /**
     * Weighted Round-Robin logic using Cache counter
     */
    private function applyWeightedRoundRobin(Collection $providers, string $groupKey): ?AiProvider
    {
        if ($providers->count() === 1) {
            return $providers->first();
        }

        // Calculate total weight
        $totalWeight = $providers->sum('weight');
        if ($totalWeight <= 0) {
            return $providers->first();
        }

        // Get and increment current index
        $indexKey = "ai_provider_rotation_index_{$groupKey}";
        $currentIndex = Cache::increment($indexKey);

        // Find position in the weight map
        $position = $currentIndex % $totalWeight;

        $accumulatedWeight = 0;
        foreach ($providers as $provider) {
            $accumulatedWeight += $provider->weight;
            if ($position < $accumulatedWeight) {
                return $provider;
            }
        }

        return $providers->first(); // fallback
    }

    public function markSuccess(AiProvider $provider, array $usage = []): void
    {
        $provider->increment('success_count');
        $provider->increment('request_count');
        $provider->update([
            'last_success_at' => now(),
            'last_used_at' => now(),
            'status' => 'active',
            'error_count' => 0,
            'tokens_used' => $provider->tokens_used + ($usage['total_tokens'] ?? 0),
            'daily_used' => $provider->daily_used + 1,
            'minute_used' => $provider->minute_used + 1,
        ]);
    }

    public function markFailure(AiProvider $provider, \Throwable|string $error): void
    {
        $message = is_string($error) ? $error : $error->getMessage();
        $errorCount = $provider->error_count + 1;

        $provider->increment('error_count');
        $provider->increment('request_count');

        $updates = [
            'last_error_at' => now(),
            'last_used_at' => now(),
            'last_error_message' => $message,
            'daily_used' => $provider->daily_used + 1,
            'minute_used' => $provider->minute_used + 1,
        ];

        if ($errorCount >= 3) {
            // Put to failed if continuous errors
            $updates['status'] = 'failed';
        }

        $provider->update($updates);
    }

    public function markRateLimited(AiProvider $provider, ?\DateTimeInterface $until = null): void
    {
        $provider->increment('error_count');
        $provider->increment('request_count');

        $provider->update([
            'status' => 'rate_limited',
            'rate_limited_until' => $until ?? now()->addSeconds(60),
            'last_error_at' => now(),
            'last_used_at' => now(),
            'last_error_message' => 'Rate Limited',
            'daily_used' => $provider->daily_used + 1,
            'minute_used' => $provider->minute_used + 1,
        ]);
    }

    public function resetProviderStatus(AiProvider $provider): void
    {
        $provider->update([
            'status' => 'active',
            'error_count' => 0,
            'rate_limited_until' => null,
            'last_error_message' => null,
        ]);
    }

    private function resetUsageWindows(): void
    {
        AiProvider::where('status', 'rate_limited')
            ->whereNotNull('rate_limited_until')
            ->where('rate_limited_until', '<=', now())
            ->update([
                'status' => 'active',
                'rate_limited_until' => null,
            ]);

        AiProvider::where('minute_used', '>', 0)
            ->where(function ($query) {
                $query->whereNull('last_used_at')
                    ->orWhere('last_used_at', '<=', now()->subMinute());
            })
            ->update(['minute_used' => 0]);

        AiProvider::where('daily_used', '>', 0)
            ->where(function ($query) {
                $query->whereNull('last_used_at')
                    ->orWhereDate('last_used_at', '<', today());
            })
            ->update(['daily_used' => 0]);
    }
}
