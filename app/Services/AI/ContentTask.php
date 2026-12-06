<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** One validated content request shared by Product and Post job configuration. */
final class ContentTask
{
    public static function normalize(array $input): array
    {
        $task = Validator::make(array_merge([
            'type' => 'blog', 'operation' => 'write', 'style' => 'professional',
            'words' => 1000, 'image_mode' => 'none', 'image_count' => 2,
            'routing_mode' => 'auto', 'provider_id' => null, 'image_provider_id' => null,
            'products' => [], 'media_ids' => [], 'source_notes' => '', 'instruction' => '',
            'max_cost_usd' => null,
            'audience' => '', 'primary_keyword' => '', 'search_intent' => '',
        ], $input), [
            'type' => ['required', Rule::in(array_keys(config('ai-content.types')))],
            'operation' => ['required', Rule::in(array_keys(config('ai-content.operations')))],
            'style' => ['required', Rule::in(array_keys(config('ai-content.styles')))],
            'words' => ['required', 'integer', 'min:100', 'max:4000'],
            'image_mode' => ['required', Rule::in(['none', 'auto', 'library', 'illustration'])],
            'image_count' => ['required', 'integer', 'min:0', 'max:'.config('ai-content.max_images')],
            'routing_mode' => ['required', Rule::in(['auto', 'preferred', 'manual'])],
            'provider_id' => ['nullable', 'integer', 'required_unless:routing_mode,auto', 'exists:ai_providers,id'],
            'image_provider_id' => ['nullable', 'integer', 'exists:ai_providers,id'],
            'products' => ['array', 'max:6'], 'products.*' => ['integer', 'distinct', 'exists:products,id'],
            'media_ids' => ['array', 'max:16'], 'media_ids.*' => ['integer', 'distinct', 'exists:media_files,id'],
            'source_notes' => ['nullable', 'string', 'max:16000'],
            'instruction' => ['nullable', 'string', 'max:4000'],
            'max_cost_usd' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'audience' => ['nullable', 'string', 'max:500'], 'primary_keyword' => ['nullable', 'string', 'max:255'],
            'search_intent' => ['nullable', 'string', Rule::in(['', 'informational', 'commercial', 'transactional', 'navigational'])],
        ])->validate();
        foreach (['products', 'media_ids'] as $field) {
            $task[$field] = array_map('intval', $task[$field]);
        }
        foreach (['words', 'image_count'] as $field) {
            $task[$field] = (int) $task[$field];
        }
        foreach (['provider_id', 'image_provider_id'] as $field) {
            $task[$field] = $task[$field] === null ? null : (int) $task[$field];
        }
        $task['max_cost_usd'] = $task['max_cost_usd'] === null ? null : (float) $task['max_cost_usd'];
        $task['search_intent'] = $task['search_intent'] ?: config('ai-content.types.'.$task['type'].'.intent');

        return $task;
    }

    public static function labels(string $key): array
    {
        return collect(config('ai-content.'.$key))->mapWithKeys(fn ($value, $id) => [$id => is_array($value) ? $value['label'] : $value])->all();
    }

    public static function errorMessage(\RuntimeException $error): string
    {
        $code = explode(':', $error->getMessage(), 2)[0];
        $message = match ($code) {
            'CONTENT_DRAFT_STALE', 'CONTENT_STUDIO_PAYLOAD_CHANGED' => 'Bản nháp đã thay đổi. Tải lại trang, xem bản mới rồi chỉnh sửa hoặc duyệt lại.',
            'CONTENT_PRODUCT_EVIDENCE_STALE', 'CONTENT_MEDIA_OR_EVIDENCE_CHANGED_REVIEW_REQUIRED' => 'Dữ kiện hoặc nguồn ảnh đã thay đổi. Tạo lại bản nháp từ dữ kiện hiện tại trước khi áp dụng.',
            'CONTENT_IMAGE_PRODUCT_MISMATCH_OR_RIGHTS_MISSING', 'CONTENT_IMAGE_UNIT_ROLE_MISMATCH' => 'Ảnh không còn khớp Product, loại dàn máy hoặc bằng chứng sử dụng. Chọn ảnh hợp lệ trong Thư viện ảnh nội dung.',
            'CONTENT_DRAFT_OPERATION_IN_PROGRESS', 'CONTENT_OPERATION_IN_PROGRESS' => 'Bản nháp đang được xử lý. Chờ tác vụ hiện tại hoàn tất rồi thử lại.',
            'CONTENT_FACT_CHECK_BLOCKED', 'CONTENT_REQUIRED_CLAIM_EVIDENCE_MISSING' => 'Nội dung có tuyên bố kỹ thuật chưa hợp lệ. Loại bỏ tuyên bố hoặc xác minh lại nguồn; các field kỹ thuật không được thay đổi bằng nội dung AI.',
            'CONTENT_DRAFT_NOT_EDITABLE', 'CONTENT_ALREADY_APPLIED' => 'Bản nháp đã áp dụng hoặc kết thúc. Tạo yêu cầu mới để tiếp tục biên tập.',
            'CONTENT_COST_UNKNOWN', 'IMAGE_BUDGET_REQUIRED' => 'Cần ngân sách và bảng giá provider đã xác nhận trước khi gọi AI.',
            'CONTENT_CONTEXT_TOO_LARGE' => 'Ngữ cảnh vượt giới hạn. Rút gọn tài liệu nguồn hoặc chia nội dung thành bài nhỏ hơn.',
            default => 'Chưa thể hoàn tất tác vụ. Kiểm tra cấu hình capability, ngân sách và nhật ký AI trước khi thử lại.',
        };

        return $message;
    }
}
