<?php

return [
    'max_request_bytes' => 262144,
    'version' => 1,
    'max_images' => 4,
    'max_sections' => 16,
    'types' => [
        'product_introduction' => ['label' => 'Giới thiệu sản phẩm', 'intent' => 'commercial', 'words' => 800],
        'blog' => ['label' => 'Kiến thức HVAC', 'intent' => 'informational', 'words' => 1200],
        'seo' => ['label' => 'Nội dung SEO', 'intent' => 'commercial', 'words' => 800],
        'buying_guide' => ['label' => 'Tư vấn chọn mua', 'intent' => 'commercial', 'words' => 1200],
        'comparison' => ['label' => 'So sánh sản phẩm', 'intent' => 'commercial', 'words' => 1200],
        'technical_explanation' => ['label' => 'Giải thích kỹ thuật', 'intent' => 'informational', 'words' => 1000],
        'feature_article' => ['label' => 'Giới thiệu tính năng', 'intent' => 'commercial', 'words' => 800],
        'marketing' => ['label' => 'Marketing', 'intent' => 'commercial', 'words' => 600],
    ],
    'operations' => [
        'write' => 'Viết mới', 'rewrite' => 'Viết lại', 'expand' => 'Mở rộng',
        'shorten' => 'Rút gọn', 'seo' => 'Biên tập SEO', 'synthesize' => 'Tổng hợp nguồn',
    ],
    'styles' => [
        'professional' => 'Chuyên nghiệp', 'technical' => 'Kỹ thuật', 'consumer' => 'Dễ hiểu',
        'sales' => 'Tư vấn bán hàng', 'educational' => 'Hướng dẫn', 'concise' => 'Ngắn gọn',
    ],
];
