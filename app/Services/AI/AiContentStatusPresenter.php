<?php

namespace App\Services\AI;

use BackedEnum;

final class AiContentStatusPresenter
{
    public function forProduct(array $resolved, ?array $worker = null): array
    {
        $view = $this->present($resolved['status'], $worker);
        if ($view['key'] === 'APPROVED') {
            $view['label'] = 'Đã duyệt · Chưa áp dụng';
        } elseif ($view['key'] === 'AVAILABLE' && ($resolved['latest_history']['status'] ?? null) === 'APPLIED') {
            $view['label'] = 'Đã áp dụng · Có thể tạo bản mới';
        }
        return $view;
    }

    /** @return array{key:string,label:string,color:string,active:bool,terminal:bool,review_required:bool} */
    public function present(string|BackedEnum|null $status, ?array $worker = null, bool $applied = false): array
    {
        $raw = $status instanceof BackedEnum ? $status->value : (string) $status;
        $key = $applied ? 'APPLIED' : $this->normalize($raw);

        $view = match ($key) {
            'AVAILABLE' => ['Sẵn sàng tạo nội dung', 'success', false, false, false],
            'NOT_GENERATED' => ['Chưa tạo', 'gray', false, true, false],
            'QUEUED' => ['Đang chờ', 'gray', true, false, false],
            'PROCESSING' => ['AI đang tạo nội dung', 'info', true, false, false],
            'VALIDATING' => ['Đang kiểm tra nội dung', 'info', true, false, false],
            'RETRYING' => ['Đang thử lại', 'info', true, false, false],
            'PAUSED' => ['Tạm dừng', 'gray', false, false, false],
            'REVIEW_REQUIRED' => ['Chờ duyệt', 'warning', false, false, true],
            'APPROVED' => ['Đã duyệt', 'success', false, false, false],
            'APPLIED' => ['Đã áp dụng', 'success', false, true, false],
            'REJECTED' => ['Đã từ chối', 'gray', false, true, false],
            'DISCARDED' => ['Đã loại bỏ', 'gray', false, true, false],
            'GENERATED' => ['Đã tạo', 'success', false, true, false],
            'EMPTY' => ['Trống', 'warning', false, true, false],
            'PARSE_FAILED' => ['Lỗi đọc phản hồi', 'danger', false, true, false],
            'VALIDATION_FAILED' => ['Không đạt kiểm tra', 'danger', false, true, false],
            'NOT_REQUESTED' => ['Không yêu cầu', 'gray', false, true, false],
            'COMPLETED' => ['Hoàn tất', 'success', false, true, false],
            'COMPLETED_WITH_ERRORS' => ['Hoàn tất, có lỗi', 'warning', false, true, false],
            'BLOCKED' => ['Bị chặn', 'warning', false, true, false],
            'FAILED' => ['Thất bại', 'danger', false, true, false],
            'CANCELLED' => ['Đã hủy', 'gray', false, true, false],
            'INTERRUPTED' => ['Có thể bị gián đoạn', 'warning', true, false, false],
            default => ['Chưa xác định', 'gray', false, false, false],
        };

        [$label, $color, $active, $terminal, $reviewRequired] = $view;
        $warning = null;
        $desired = strtoupper((string) ($worker['desired_state'] ?? ''));
        $health = strtoupper((string) ($worker['health'] ?? ''));

        if ($key === 'QUEUED' && $desired === 'DISABLED') {
            $warning = 'Đã tạo yêu cầu nhưng AI worker đang tắt.';
        }

        if (in_array($key, ['PROCESSING', 'VALIDATING', 'RETRYING'], true)
            && in_array($health, ['STALE', 'OFFLINE', 'UNKNOWN'], true)) {
            $key = 'INTERRUPTED';
            [$label, $color, $active, $terminal, $reviewRequired] = match ($key) {
                'INTERRUPTED' => ['Có thể bị gián đoạn', 'warning', true, false, false],
            };
            $warning = $health === 'STALE'
                ? 'Worker heartbeat đã cũ; tiến trình có thể bị gián đoạn.'
                : 'Worker hiện không online; tiến trình có thể bị gián đoạn.';
        }

        return [
            'key' => $key,
            'label' => $label,
            'color' => $color,
            'active' => $active,
            'terminal' => $terminal,
            'review_required' => $reviewRequired,
            'warning' => $warning,
            'internal_status' => $raw,
        ];
    }

    public function normalize(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'available' => 'AVAILABLE',
            '', 'not_generated' => 'NOT_GENERATED',
            'draft', 'pending', 'queued' => 'QUEUED',
            'processing', 'running', 'generating' => 'PROCESSING',
            'validating', 'fact_checking' => 'VALIDATING',
            'retrying' => 'RETRYING',
            'paused' => 'PAUSED',
            'needs_review', 'review_required' => 'REVIEW_REQUIRED',
            'approved', 'reviewed' => 'APPROVED',
            'applied' => 'APPLIED',
            'rejected' => 'REJECTED',
            'discarded' => 'DISCARDED',
            'generated', 'passed', 'valid' => 'GENERATED',
            'empty' => 'EMPTY',
            'parse_failed' => 'PARSE_FAILED',
            'validation_failed' => 'VALIDATION_FAILED',
            'not_requested', 'skipped' => 'NOT_REQUESTED',
            'warning', 'validation_warning' => 'COMPLETED_WITH_ERRORS',
            'completed', 'completed_verified', 'done' => 'COMPLETED',
            'completed_with_errors', 'completed_with_warnings' => 'COMPLETED_WITH_ERRORS',
            'blocked' => 'BLOCKED',
            'failed', 'failed_terminal', 'stuck' => 'FAILED',
            'cancelled', 'canceled' => 'CANCELLED',
            default => strtoupper(trim((string) $status)),
        };
    }

    public function safeReason(?string $code): ?string
    {
        if (blank($code)) {
            return null;
        }

        $governanceReasons = [
            'active_draft_or_apply_conflict' => 'Sản phẩm đang có draft hoặc luồng áp dụng khác.',
            'duplicate_in_progress' => 'Sản phẩm đang có yêu cầu AI trùng đang xử lý.',
            'blocked_permission_revoked' => 'Quyền AI của người tạo không còn hợp lệ.',
            'stale_technical_context' => 'Dữ liệu kỹ thuật đã thay đổi, cần tạo lại yêu cầu.',
            'single_operator_configuration_invalid' => 'Cấu hình rollout AI chưa hợp lệ. Quản trị vận hành cần kiểm tra operator và chế độ duyệt thủ công.',
            'single_operator_operator_mismatch' => 'Rollout hiện chỉ cho operator được chỉ định thực hiện thao tác này.',
            'super_admin_break_glass_only' => 'Rollout yêu cầu operator được ủy quyền. Chính sách hiện tại giới hạn tài khoản Super Admin.',
        ];
        $normalizedCode = strtolower((string) $code);
        if (isset($governanceReasons[$normalizedCode])) {
            return $governanceReasons[$normalizedCode];
        }

        return match (strtolower((string) $code)) {
            'content_too_short', 'minimum_length' => 'Nội dung quá ngắn.',
            'missing_heading_structure', 'invalid_heading_structure' => 'Nội dung chưa có cấu trúc H2/H3 hợp lệ.',
            'unsupported_technical_claim', 'hallucinated_technical_claim' => 'Có thông tin kỹ thuật không được dữ liệu hiện có hỗ trợ.',
            'faq_missing_data' => 'FAQ cần dữ liệu hiện chưa có.',
            'provider_timeout', 'provider_unavailable', 'rate_limited' => 'Nhà cung cấp AI tạm thời không phản hồi.',
            'missing_api_key' => 'Nhà cung cấp AI chưa được cấu hình.',
            'job_cancelled' => 'Yêu cầu đã được hủy.',
            'queue_job_stuck_timeout' => 'Worker không hoàn tất yêu cầu trong thời gian cho phép.',
            'policy_blocked' => 'Nội dung chứa claim chưa có bằng chứng hoặc bị policy chặn: cần chỉnh sửa hoặc cập nhật nguồn xác minh.',
            default => 'Không thể hoàn tất yêu cầu. Operator có thể xem chi tiết kỹ thuật.',
        };
    }

    public function fieldLabel(string $field): string
    {
        return match ($field) {
            'content', 'content_html', 'long_description' => 'Nội dung dài',
            'seo', 'seo_title' => 'SEO title',
            'meta', 'meta_description', 'seo_description' => 'Meta description',
            'faq', 'faqs' => 'FAQ',
            'merchant' => 'Google Merchant',
            'tags' => 'Thẻ nội dung',
            'internal_links' => 'Liên kết nội bộ',
            'og' => 'Open Graph',
            default => str($field)->replace('_', ' ')->title()->toString(),
        };
    }
}
