<?php

namespace App\Services\Catalog;

use App\Models\CatalogModel;
use Illuminate\Support\Collection;

/** Logical consolidation: retain every row, compare evidence before choosing a representative. */
final class CatalogModelIdentity
{
    public function payload(CatalogModel $model): array
    {
        $attributes = $model->getAttributes();
        unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
        $technical = isset($attributes['technical_data_json'])
            ? $this->canonicalJson(json_decode($attributes['technical_data_json'], false, 512, JSON_THROW_ON_ERROR))
            : null;
        unset($attributes['technical_data_json']);
        $attributes = $this->normalize($attributes);
        $attributes['technical_data_json'] = $technical;
        ksort($attributes);
        $fields = $model->fields->map(function ($field): array {
            $attributes = $field->getAttributes();
            unset($attributes['id'], $attributes['catalog_model_id'], $attributes['created_at'], $attributes['updated_at']);
            return $this->normalize($attributes);
        })->sortBy(fn ($field) => json_encode($field, JSON_THROW_ON_ERROR))->values()->all();

        return ['model' => $attributes, 'fields' => $fields];
    }

    public function fingerprint(CatalogModel $model): string
    {
        return hash('sha256', json_encode($this->payload($model), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function representative(Collection $models): CatalogModel
    {
        if ($models->isEmpty()) throw new \InvalidArgumentException('CATALOG_MODEL_NOT_FOUND');
        if ($models->map(fn ($model) => $this->fingerprint($model))->unique()->count() !== 1) {
            throw new \InvalidArgumentException('CATALOG_MODEL_CONFLICT: duplicate model identities have different data or provenance. IDs: '.$models->pluck('id')->implode(','));
        }

        // ID is only a deterministic local tie-break after full evidence equality.
        return $models->sortBy('id')->first();
    }

    /** Recognize the pre-governance structured-row layout without promoting its trust. */
    public function matchesIngestion(CatalogModel $stored, CatalogModel $candidate): bool
    {
        $actual = $this->payload($stored);
        $expected = $this->payload($candidate);
        if (json_encode($actual, JSON_THROW_ON_ERROR) === json_encode($expected, JSON_THROW_ON_ERROR)) return true;
        if (($actual['model']['verification_status'] ?? '') !== 'unverified'
            || ($actual['model']['section_type'] ?? '') !== 'unknown'
            || ($expected['model']['section_type'] ?? '') !== 'unknown') return false;
        foreach ($actual['fields'] as $field) {
            if (($field['verification_status'] ?? '') !== 'unverified'
                || ($field['source_section'] ?? '') !== 'unknown'
                || ($field['verified_at'] ?? null) !== null
                || ($field['extraction_method'] ?? null) !== null
                || ($field['source_row_label'] ?? null) !== null) return false;
        }
        $expected['model']['verification_status'] = 'unverified';
        foreach ($expected['fields'] as &$field) {
            $field['verification_status'] = 'unverified';
            $field['extraction_method'] = null;
            $field['source_row_label'] = null;
        }
        unset($field);
        // Every original identity, value, unit, row/column source_text and other
        // evidence attribute must still match. No stored evidence is changed.
        return json_encode($actual, JSON_THROW_ON_ERROR) === json_encode($expected, JSON_THROW_ON_ERROR);
    }

    private function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) ksort($value);
            return array_map(fn ($item) => $this->normalize($item), $value);
        }
        return $value === null ? null : (string) $value;
    }

    private function canonicalJson(mixed $value): mixed
    {
        if (is_object($value)) {
            $items = get_object_vars($value);
            ksort($items);
            $canonical = new \stdClass;
            foreach ($items as $key => $item) $canonical->$key = $this->canonicalJson($item);
            return $canonical;
        }
        if (! is_array($value)) return $value;
        if (! array_is_list($value)) ksort($value);
        return array_map(fn ($item) => $this->canonicalJson($item), $value);
    }
}
