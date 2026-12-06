<?php

return [
    'version' => 1,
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
    'fields' => [
        'short_description' => 'Giới thiệu ngắn', 'description' => 'Giới thiệu đầy đủ',
        'seo_title' => 'SEO Title', 'seo_description' => 'SEO Description',
    ],
    'prompt_templates' => [
        'default_v1' => 'dealer-content-v1',
        'local_seo_v1' => 'dealer-local-seo-v1',
        'service_v1' => 'dealer-service-v1',
    ],
];
