<?php

namespace App\Services\DataTransfer\Modules;

use App\Models\Dealer;
use App\Models\Redirect;
use App\Services\DataTransfer\Contracts\ImportHandlerInterface;
use App\Services\DataTransfer\DealerDataContract;
use App\Services\Dealer\DealerOnboardingSettings;
use App\Services\Dealer\DealerValidation;
use App\Services\SlugGeneratorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DealerImportHandler implements ImportHandlerInterface
{
    public function validateRow(array $row, string $mode, string $matchingKey): array
    {
        try {
            $existing = $this->findExisting($row, $matchingKey);
            if ($existing?->trashed()) {
                throw new \InvalidArgumentException('Đại lý đã xóa; không tự khôi phục qua import.');
            }
            if ($mode === 'create' && $existing) {
                throw new \InvalidArgumentException('Đại lý đã tồn tại; Create không được ghi đè.');
            }
            if ($mode === 'update' && ! $existing) {
                throw new \InvalidArgumentException('Không tìm thấy Đại lý để cập nhật.');
            }
            if (array_diff(array_keys($row), DealerDataContract::fields())) {
                throw new \InvalidArgumentException('Có cột ngoài hợp đồng Dealer; không nhận ID/FK nội bộ.');
            }
            $data = $this->attributes($row, $existing);
            if ($existing?->is_active && isset($data['slug']) && $data['slug'] !== $existing->slug) {
                throw new \InvalidArgumentException('Đổi slug công khai tại trang sửa Đại lý để lưu redirect 301.');
            }
            $merged = array_replace($existing?->getRawOriginal() ?? [], $data);
            $generateCode = ! $existing && blank($merged['code'] ?? null)
                && $matchingKey === 'slug' && filled($merged['slug'] ?? null)
                && app(DealerOnboardingSettings::class)->get('auto_generate_code');
            if ($generateCode && $merged['slug'] !== app(SlugGeneratorService::class)->normalize($merged['slug'], 'dai-ly')) {
                throw new \InvalidArgumentException('Import thiếu mã cần slug chuẩn, ổn định để đối chiếu khi chạy lại.');
            }
            if (filled($merged['slug'] ?? null) && Redirect::withTrashed()->where('source_url', route('dealers.show', $merged['slug'], false))->exists()) {
                throw new \InvalidArgumentException('Slug đã dành cho URL lịch sử.');
            }
            Validator::make($merged, [
                'code' => [$generateCode ? 'nullable' : 'required', 'string', 'max:255'], 'slug' => ['nullable', 'string', 'max:200'],
                'short_description' => ['nullable', 'string', 'max:1000'], 'description' => ['nullable', 'string', 'max:1000000'],
                'seo_title' => ['nullable', 'string', 'max:255'], 'seo_description' => ['nullable', 'string', 'max:1000'],
                'sort_order' => ['sometimes', 'integer'], 'logo' => ['nullable', 'string', 'max:1000'], 'cover_image' => ['nullable', 'string', 'max:1000'],
            ])->validate();
            foreach (['code', 'slug'] as $unique) {
                if (filled($merged[$unique] ?? null) && Dealer::withTrashed()->where($unique, $merged[$unique])->when($existing, fn ($q) => $q->whereKeyNot($existing->id))->exists()) {
                    throw new \InvalidArgumentException("{$unique} thuộc Đại lý khác.");
                }
            }
            app(DealerValidation::class)->validate($merged);
            foreach (DealerDataContract::RELATIONS as $field) {
                if (array_key_exists($field, $row)) {
                    DealerDataContract::resolveRelation($field, $row[$field]);
                }
            }

            return [];
        } catch (ValidationException $error) {
            return $error->validator->errors()->all();
        } catch (\InvalidArgumentException $error) {
            return [$error->getMessage()];
        }
    }

    public function findExisting(array $row, string $matchingKey): ?Dealer
    {
        if (! in_array($matchingKey, ['code', 'slug'], true)) {
            throw new \InvalidArgumentException('Dealer chỉ match bằng code hoặc slug.');
        }

        return filled($row[$matchingKey] ?? null) ? Dealer::withTrashed()->where($matchingKey, trim((string) $row[$matchingKey]))->first() : null;
    }

    public function importRow(array $row, string $mode, string $matchingKey): string
    {
        return DB::transaction(function () use ($row, $mode, $matchingKey): string {
            $errors = $this->validateRow($row, $mode, $matchingKey);
            if ($errors) {
                throw new \InvalidArgumentException(implode('; ', $errors));
            }
            $existing = $this->findExisting($row, $matchingKey);
            $dealer = $existing ? Dealer::lockForUpdate()->findOrFail($existing->id) : new Dealer;
            $data = $this->attributes($row, $dealer->exists ? $dealer : null);
            $dealer->fill($data);
            $changed = $dealer->isDirty();
            $dealer->saveOrFail();
            foreach (DealerDataContract::RELATIONS as $field) {
                if (! array_key_exists($field, $row)) {
                    continue;
                }
                $relation = DealerDataContract::RELATION_MAP[$field]['relation'];
                $sync = $dealer->{$relation}()->sync(DealerDataContract::resolveRelation($field, $row[$field])->modelKeys());
                if (array_filter($sync)) {
                    $changed = true;
                }
            }

            return ! $existing ? 'created' : ($changed ? 'updated' : 'skipped');
        }, attempts: 5);
    }

    private function attributes(array $row, ?Dealer $existing): array
    {
        $data = [];
        $booleans = ['is_active', 'is_featured', 'is_verified', 'review_enabled', 'reviews_visible', 'is_indexable'];
        foreach ($row as $field => $value) {
            if (in_array($field, DealerDataContract::RELATIONS, true) || str_ends_with($field, '_code') || str_ends_with($field, '_slug')) {
                continue;
            }
            if (! $existing && $value === '' && (in_array($field, $booleans, true) || $field === 'sort_order')) {
                continue;
            }
            if ($value === '__NULL__') {
                $value = null;
            }
            // Blank scalar preserves existing data. JSON null / __NULL__ clears.
            elseif ($value === '' && $existing) {
                continue;
            } elseif ($value === '') {
                $value = null;
            }
            if (in_array($field, $booleans, true)) {
                $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null || $parsed === null) {
                    throw new \InvalidArgumentException("{$field} phải là true/false hoặc 1/0.");
                }
                $value = $parsed;
            }
            if ($field === 'code' && $existing && $value !== $existing->code) {
                throw new \InvalidArgumentException('Không được đổi mã định danh Đại lý qua import.');
            }
            $data[$field] = $value;
        }
        foreach (DealerDataContract::GEOGRAPHY as $prefix => [$relation, $scheme, $kind, $parent]) {
            $present = array_key_exists($prefix.'_code', $row) || array_key_exists($prefix.'_slug', $row);
            if (! $present) {
                continue;
            }
            $code = $row[$prefix.'_code'] ?? null;
            $slug = $row[$prefix.'_slug'] ?? null;
            $clear = $code === '__NULL__' || (array_key_exists($prefix.'_code', $row) && $code === null);
            if ($clear) {
                $data[$prefix.'_id'] = null;

                continue;
            }
            if (blank($code) && blank($slug)) {
                if (! $existing) {
                    $data[$prefix.'_id'] = null;
                }

                continue;
            }
            $parentId = $parent ? (array_key_exists($parent.'_id', $data) ? $data[$parent.'_id'] : $existing?->{$parent.'_id'}) : null;
            if ($parent && ! $parentId) {
                throw new \InvalidArgumentException("{$prefix} cần địa giới cha hợp lệ.");
            }
            $unit = DealerDataContract::resolveUnit($code, $slug, $kind, $parentId, $scheme);
            if (! $unit) {
                throw new \InvalidArgumentException("Không tìm thấy địa giới {$prefix} theo code/slug.");
            }
            $data[$prefix.'_id'] = $unit->id;
        }

        return $data;
    }
}
