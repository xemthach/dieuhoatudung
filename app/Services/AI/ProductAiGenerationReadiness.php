<?php

namespace App\Services\AI;

use App\Models\Product;
use App\Models\User;
use App\Services\Product\ProductContentEligibilityPolicy;

final class ProductAiGenerationReadiness
{
    public function __construct(
        private readonly ProductContentEligibilityPolicy $eligibility,
        private readonly AIWorkerReadinessService $worker,
        private readonly AiProviderReadinessService $provider,
        private readonly AiProductContentStateResolver $states,
    ) {}

    /** @return array<string,mixed> */
    public function resolve(Product $product, array|string $scope, ?array $runtime = null): array
    {
        $content = $this->eligibility->evaluate($product, $scope);
        $runtime ??= $this->runtimeSnapshot();
        $worker = $runtime['worker'];
        $provider = $runtime['provider'];
        $blockers = array_map(fn (string $code): array => $this->blocker($code), (array) $content['reasons']);

        $current = $this->states->resolve($product);
        if ($current['product_state'] === 'INVARIANT_BLOCKED') {
            foreach ((array) ($current['blockers'] ?: [$current['state_issue']]) as $code) {
                if (filled($code)) $blockers[] = $this->blocker((string) $code);
            }
        }

        if (! $worker['ready']) $blockers[] = $this->blocker('WORKER_OFFLINE');
        if (! $provider['ready']) $blockers[] = $this->blocker('PROVIDER_NOT_CONFIGURED');

        $blockers = collect($blockers)->unique('code')->values()->all();

        return [
            'can_generate' => $blockers === [],
            'mandatory_blockers' => $blockers,
            'first_blocker' => $blockers[0] ?? null,
            'warnings' => [],
            'worker' => $worker,
            'provider' => $provider,
            'next_actions' => array_values(array_unique(array_column($blockers, 'next_action'))),
        ];
    }

    /** @return array{worker:array<string,mixed>,provider:array<string,mixed>} */
    public function runtimeSnapshot(): array
    {
        return [
            'worker' => $this->worker->snapshot(),
            'provider' => $this->provider->summary(),
        ];
    }

    /** Read-only explanation for the generation action on an authorized Product page. */
    public function inspectGeneration(Product $product, User $actor, array|string $scope): array
    {
        $permission = 'product.ai_generate';
        if (! $actor->is_active || ! $actor->can($permission)) {
            $blockers = [$this->blocker('ACTION_NOT_AUTHORIZED')];
        } else {
            $blockers = $this->resolve($product, $scope)['mandatory_blockers'];
            $denial = app(SingleOperatorControlledRolloutPolicy::class)->denialFor($actor, 'GENERATE');
            if ($denial !== null) array_unshift($blockers, $this->blocker($denial));
        }

        return [
            'operation' => 'GENERATE', 'decision' => $blockers === [] ? 'ALLOW' : 'BLOCK',
            'permission' => $permission, 'policy_version' => app(AiGuardPolicy::class)->version(),
            'first_blocker' => $blockers[0] ?? null, 'blockers' => $blockers,
        ];
    }

    /** @return array<int,true> */
    public function activeConflictProductIds(array $productIds, array $excludedDraftIds = [], array $excludedItemIds = []): array
    {
        return $this->eligibility->activeConflictProductIds($productIds, $excludedDraftIds, $excludedItemIds);
    }

    /**
     * Bounded-query generation preflight shared by Product-list entry points.
     * Existing actionable drafts remain blockers unless their IDs are explicitly
     * supplied as evidence being superseded by a regenerate operation.
     *
     * @return array{selected:int,ready:int,blocked:int,warning:int,ready_ids:array<int,int>,rows:array<int,array<string,mixed>>,runtime:array<string,mixed>}
     */
    public function resolveMany(array $productIds, array $scope, array $excludedDraftIds = [], array $excludedItemIds = []): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $products = Product::query()->whereKey($ids)->with([
            'brand:id,name',
            'category:id,name',
            'aiProductJobItems.draft',
            'aiProductDrafts',
        ])->get()->keyBy('id');
        $runtime = $this->runtimeSnapshot();
        $conflicts = $this->activeConflictProductIds($ids, $excludedDraftIds, $excludedItemIds);
        $rows = [];
        $readyIds = [];

        foreach ($ids as $id) {
            $product = $products->get($id);
            if (! $product) {
                $blocker = $this->blocker('INVALID_TARGET_PRODUCT');
                $rows[] = [
                    'product_id' => $id,
                    'can_generate' => false,
                    'mandatory_blockers' => [$blocker],
                    'first_blocker' => $blocker,
                    'warnings' => [],
                    'next_actions' => ['FIX_PRODUCT_DATA'],
                ];
                continue;
            }

            $result = $this->resolve($product, array_merge($scope, ['_active_conflict' => isset($conflicts[$id])]), $runtime);
            $rows[] = ['product_id' => $id, 'product_name' => (string) $product->name] + $result;
            if ($result['can_generate']) $readyIds[] = $id;
        }

        return [
            'selected' => count($ids),
            'ready' => count($readyIds),
            'blocked' => count($ids) - count($readyIds),
            'warning' => count(array_filter($rows, fn (array $row): bool => ($row['warnings'] ?? []) !== [])),
            'ready_ids' => $readyIds,
            'rows' => $rows,
            'runtime' => $runtime,
        ];
    }

    /** @return array{code:string,message:string,next_action:string,overrideable:bool} */
    private function blocker(string $code): array
    {
        return [
            'code' => $code,
            'operation' => 'GENERATE',
            'category' => match ($code) {
                'ACTION_NOT_AUTHORIZED', 'SINGLE_OPERATOR_OPERATOR_MISMATCH', 'SUPER_ADMIN_BREAK_GLASS_ONLY' => 'AUTHORIZATION',
                'SINGLE_OPERATOR_CONFIGURATION_INVALID' => 'OPERATIONAL_STATE',
                'WORKER_OFFLINE', 'PROVIDER_NOT_CONFIGURED', 'ACTIVE_DRAFT_OR_APPLY_CONFLICT' => 'OPERATIONAL_STATE',
                'MINIMUM_PRODUCT_IDENTITY_INSUFFICIENT' => 'MISSING_EVIDENCE',
                default => 'DATA_INTEGRITY',
            },
            'message' => match (true) {
                $code === 'ACTION_NOT_AUTHORIZED' => 'Tài khoản cần quyền tạo nội dung AI cho sản phẩm.',
                $code === 'WORKER_OFFLINE' => 'AI worker hiện không hoạt động.',
                $code === 'PROVIDER_NOT_CONFIGURED' => 'Chưa có AI provider hoạt động và được cấu hình.',
                $code === 'ACTIVE_DRAFT_OR_APPLY_CONFLICT' => 'Đã có bản nháp hoặc thao tác Apply đang chờ xử lý.',
                $code === 'MINIMUM_PRODUCT_IDENTITY_INSUFFICIENT' => 'Sản phẩm thiếu tên/model hoặc ngữ cảnh thương hiệu.',
                default => app(AiContentStatusPresenter::class)->safeReason($code),
            },
            'next_action' => match ($code) {
                'ACTION_NOT_AUTHORIZED' => 'REQUEST_GENERATE_PERMISSION',
                'SINGLE_OPERATOR_CONFIGURATION_INVALID', 'SINGLE_OPERATOR_OPERATOR_MISMATCH', 'SUPER_ADMIN_BREAK_GLASS_ONLY' => 'CONTACT_ROLLOUT_OWNER',
                'WORKER_OFFLINE' => 'VIEW_AI_STATUS',
                'PROVIDER_NOT_CONFIGURED' => 'CONFIGURE_PROVIDER',
                'ACTIVE_DRAFT_OR_APPLY_CONFLICT' => 'VIEW_EXISTING_DRAFT',
                default => 'FIX_PRODUCT_DATA',
            },
            'overrideable' => false,
        ];
    }
}
