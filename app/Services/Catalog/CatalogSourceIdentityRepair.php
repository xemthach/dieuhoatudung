<?php

namespace App\Services\Catalog;

use App\Models\CatalogSource;
use App\Models\ImportGovernanceAudit;
use Illuminate\Support\Facades\DB;

/** Verify legacy structured source bytes against every persisted model and field. */
final class CatalogSourceIdentityRepair
{
    public function __construct(
        private CatalogStructuredExtractor $extractor,
        private CatalogModelIdentity $identity,
    ) {}

    public function inspect(array $sourceIds): array
    {
        $sources = [];
        foreach ($sourceIds as $id) {
            $source = CatalogSource::with('models.fields')->findOrFail($id);
            $inspection = $this->extractor->inspectFile([
                'path' => $source->uploaded_file, 'extension' => $source->source_type,
                'section_type' => $source->section_type,
            ]);
            if (filled($source->source_sha256) && ! hash_equals($source->source_sha256, $inspection['sha256'])) {
                throw new \InvalidArgumentException('CATALOG_SOURCE_CONTENT_CHANGED: '.$source->id);
            }
            $seen = [];
            $groups = [];
            foreach ($inspection['models'] as $candidate) {
                $expected = $this->extractor->candidateModel($source->id, $candidate);
                $matches = $source->models->filter(fn ($model) =>
                    (filled($expected->normalized_model) && $model->normalized_model === $expected->normalized_model)
                    || (filled($expected->normalized_sku) && $model->normalized_sku === $expected->normalized_sku));
                $representative = $this->identity->representative($matches);
                if (! $this->identity->matchesIngestion($representative, $expected)) {
                    throw new \InvalidArgumentException('CATALOG_SOURCE_PAYLOAD_MISMATCH: source '.$source->id.' model '.$representative->id);
                }
                foreach ($matches as $match) {
                    if (isset($seen[$match->id])) throw new \InvalidArgumentException('CATALOG_SOURCE_ROW_AMBIGUOUS');
                    $seen[$match->id] = true;
                }
                $groups[] = [
                    'canonical_model_id' => $representative->id,
                    'equivalent_model_ids' => $matches->pluck('id')->sort()->values()->all(),
                    'evidence_sha256' => $this->identity->fingerprint($representative),
                ];
            }
            if (count($seen) !== $source->models->count() || $groups === []) {
                throw new \InvalidArgumentException('CATALOG_SOURCE_MODEL_COVERAGE_INCOMPLETE: '.$source->id);
            }
            $sources[] = [
                'source_id' => $source->id,
                'file_sha256' => $inspection['sha256'],
                'source_snapshot' => $source->getRawOriginal(),
                'model_snapshot_sha256' => hash('sha256', json_encode($source->models->map(fn ($model) => [
                    'raw' => $model->getRawOriginal(),
                    'fields' => $model->fields->sortBy('id')->map->getRawOriginal()->values()->all(),
                ])->sortBy('raw.id')->values()->all(), JSON_THROW_ON_ERROR)),
                'groups' => $groups,
            ];
        }
        return ['version' => 1, 'database' => DB::connection()->getDatabaseName(), 'sources' => $sources];
    }

    public function digest(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function apply(array $plan, string $expectedDigest, int $actorId): array
    {
        if (! hash_equals($expectedDigest, $this->digest($plan))) throw new \InvalidArgumentException('CATALOG_REPAIR_PLAN_DIGEST_MISMATCH');
        return DB::transaction(function () use ($plan, $expectedDigest, $actorId): array {
            $ids = array_column($plan['sources'], 'source_id');
            CatalogSource::whereIn('id', $ids)->lockForUpdate()->get();
            \App\Models\CatalogModel::whereIn('catalog_source_id', $ids)->lockForUpdate()->get();
            \App\Models\CatalogModelField::whereIn('catalog_model_id', \App\Models\CatalogModel::whereIn('catalog_source_id', $ids)->select('id'))->lockForUpdate()->get();
            if (! hash_equals($expectedDigest, $this->digest($this->inspect($ids)))) {
                throw new \InvalidArgumentException('CATALOG_REPAIR_PLAN_STALE');
            }
            foreach ($plan['sources'] as $item) {
                $source = CatalogSource::findOrFail($item['source_id']);
                if (blank($source->source_sha256)) {
                    $source->update(['source_sha256' => $item['file_sha256']]);
                    ImportGovernanceAudit::create([
                        'policy_key' => 'catalog_source.identity_verified',
                        'old_mode' => 'MISSING', 'new_mode' => 'VERIFIED',
                        'reason' => 'Source file exactly matches all persisted model and field payloads; no Product values changed.',
                        'changed_by' => $actorId, 'changed_at' => now(),
                        'context_json' => ['plan_sha256' => $expectedDigest, 'source_id' => $source->id,
                            'before' => $item['source_snapshot'], 'after_sha256' => $item['file_sha256'],
                            'equivalent_groups' => $item['groups']],
                    ]);
                }
            }
            return ['verified_sources' => count($ids), 'models_deleted' => 0, 'products_updated' => 0];
        });
    }
}
