<?php

return [
    'version' => 2,
    'types' => [
        'professional' => 'Giới thiệu chuyên nghiệp',
        'short' => 'Giới thiệu ngắn',
        'seo_local' => 'SEO địa phương',
        'service_focused' => 'Tập trung dịch vụ',
        'brand_focused' => 'Tập trung thương hiệu',
        'rewrite' => 'Viết lại',
        'expand' => 'Mở rộng',
        'summarize' => 'Tóm tắt',
    ],
    'tones' => [
        'professional' => 'Chuyên nghiệp', 'natural' => 'Tự nhiên', 'friendly' => 'Gần gũi',
        'marketing' => 'Marketing có kiểm soát', 'neutral' => 'Trung lập',
    ],
    'lengths' => [
        'concise' => ['label' => 'Ngắn', 'max_tokens' => 1800, 'short_chars' => [80, 180], 'body_chars' => [280, 700]],
        'standard' => ['label' => 'Chuẩn', 'max_tokens' => 3500, 'short_chars' => [120, 280], 'body_chars' => [500, 1400]],
        'detailed' => ['label' => 'Dài', 'max_tokens' => 4500, 'short_chars' => [180, 400], 'body_chars' => [800, 2200]],
    ],
    'fields' => [
        'short_description' => 'Giới thiệu ngắn', 'description' => 'Giới thiệu đầy đủ',
        'seo_title' => 'SEO Title', 'seo_description' => 'SEO Description',
    ],
    'prompt_templates' => [
        'default_v1' => 'dealer-content-v1',
        'local_seo_v1' => 'dealer-local-seo-v1',
        'service_v1' => 'dealer-service-v1',
    ],
    'prompt_profiles' => [
        'default_v1' => [
            'label' => 'dealer-content-v1',
            'system' => 'Bạn là biên tập viên nội dung Đại lý HVAC. Chỉ dùng VERIFIED_INTERNAL_CONTEXT. Không bịa số liệu, chứng chỉ, độc quyền, bảo hành hay đánh giá so sánh nếu không có trong ngữ cảnh. Trả JSON đúng các field được yêu cầu.',
            'user' => 'Viết nội dung giới thiệu đại lý trung lập, rõ địa chỉ và dịch vụ đã xác minh. short_description là tóm tắt; description mở rộng nhưng không sao chép nguyên văn short_description. SEO chỉ dùng tên, địa điểm và dịch vụ có trong ngữ cảnh.',
        ],
        'local_seo_v1' => [
            'label' => 'dealer-local-seo-v1',
            'system' => 'Bạn tối ưu nội dung đại lý theo địa phương. Chỉ dùng tên đại lý, địa chỉ, tỉnh/xã, thương hiệu và dịch vụ trong VERIFIED_INTERNAL_CONTEXT. Không thêm từ khóa địa danh ngoài ngữ cảnh. Trả JSON.',
            'user' => 'Ưu tiên SEO địa phương: seo_title ngắn, chứa tên đại lý và khu vực; seo_description nêu dịch vụ đã liệt kê. Không tuyên bố phủ sóng toàn quốc nếu không có trong ngữ cảnh.',
        ],
        'service_v1' => [
            'label' => 'dealer-service-v1',
            'system' => 'Bạn viết nội dung đại lý tập trung dịch vụ HVAC đã gắn. Không thêm dịch vụ ngoài danh sách. Không bịa thương hiệu. Trả JSON.',
            'user' => 'Nhấn mạnh các dịch vụ đã xác minh, giữ giọng tư vấn. Không hứa thời gian bảo hành, giá hay chứng nhận nếu không có trong ngữ cảnh.',
        ],
    ],
    'tone_guidance' => [
        'professional' => 'Giọng chuyên nghiệp, câu ngắn, không khẩu hiệu.',
        'natural' => 'Giọng tự nhiên, dễ đọc, vẫn trung lập.',
        'friendly' => 'Giọng gần gũi nhưng không suồng sã, không emoji.',
        'marketing' => 'Giọng bán hàng có kiểm soát, không so sánh tuyệt đối.',
        'neutral' => 'Giọng trung lập, chỉ nêu sự kiện từ ngữ cảnh.',
    ],
];
