<?php

namespace App\Services\Catalogue;

use App\Models\Product;

final class CatalogueDossierPublicService
{
    /** Only evidence whose model and statement were both explicitly approved is public. */
    public function rows(Product $product): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('catalog_dossier_models')) {
            return [];
        }
        return $product->dossierModels()
            ->where('review_state', 'approved')
            ->with(['source', 'approvedStatements' => fn ($query) => $query->orderBy('pdf_page')->orderBy('field_key')])
            ->get()
            ->flatMap(fn ($model) => $model->approvedStatements->map(fn ($statement) => [
                'model' => $model->model_raw,
                'role' => $model->role,
                'kind' => $statement->kind,
                'label' => $statement->label ?: $statement->field_key,
                'value' => $this->value($statement),
                'condition' => $statement->condition_text,
                'detail' => $statement->detail,
                'target' => $statement->target_model ?: $statement->paired_model,
                'quantity' => $statement->quantity,
                'source' => $model->source?->catalog_title ?: $model->source?->filename,
                'page' => $statement->pdf_page,
            ]))
            ->values()
            ->all();
    }

    private function value($statement): ?string
    {
        return match ($statement->kind) {
            'spec' => trim(implode(' ', array_filter([$statement->raw_value, $statement->unit], fn ($part) => $part !== null && $part !== ''))),
            'feature' => trim(implode(' · ', array_filter([$statement->feature_state, $statement->detail]))),
            'relation' => trim(implode(' · ', array_filter([$statement->target_model, $statement->quantity ? '× ' . $statement->quantity : null]))),
            default => null,
        };
    }
}
