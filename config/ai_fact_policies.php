<?php

return [
    'modules' => ['product' => 'Product', 'blog' => 'Blog/Post', 'dealer' => 'Dealer', 'seo' => 'SEO/Marketing', 'studio' => 'Content Studio'],
    'module_defaults' => [
        'dealer' => ['chinh_hang' => 'BLOCK', 'tot_nhat' => 'BLOCK', 'gia_tot_nhat' => 'BLOCK', 'warranty' => 'BLOCK'],
        'seo' => ['vat' => 'BLOCK', 'warranty' => 'BLOCK', 'mien_phi' => 'BLOCK', 'co_cq' => 'BLOCK'],
    ],
    'rules' => [
        'specific_btu_result' => ['label' => 'Kết quả BTU theo phòng', 'category' => 'calculation', 'default' => 'WARN'],
        'btu_per_m2' => ['label' => 'Công thức BTU/m²', 'category' => 'calculation', 'default' => 'WARN'],
        'verified_product_capacity' => ['label' => 'Công suất Product đã xác minh', 'category' => 'technical', 'default' => 'BLOCK', 'mandatory' => true],
        'verified_product_specifications' => ['label' => 'Thông số Product đã xác minh', 'category' => 'technical', 'default' => 'BLOCK', 'mandatory' => true],
        'price' => ['label' => 'Tuyên bố giá', 'category' => 'commercial', 'default' => 'WARN'],
        'warranty' => ['label' => 'Tuyên bố bảo hành', 'category' => 'commercial', 'default' => 'WARN'],
        'vat' => ['label' => 'VAT', 'category' => 'commercial', 'default' => 'WARN'],
        'chinh_hang' => ['label' => 'Chính hãng', 'category' => 'marketing', 'default' => 'WARN'],
        'tot_nhat' => ['label' => 'Tốt nhất', 'category' => 'marketing', 'default' => 'WARN'],
        'gia_tot_nhat' => ['label' => 'Giá tốt nhất', 'category' => 'marketing', 'default' => 'WARN'],
        'tiet_kiem_nhat' => ['label' => 'Tiết kiệm nhất', 'category' => 'marketing', 'default' => 'WARN'],
        'mien_phi' => ['label' => 'Miễn phí', 'category' => 'commercial', 'default' => 'WARN'],
        'vuot_troi' => ['label' => 'Vượt trội', 'category' => 'marketing', 'default' => 'WARN'],
        'co_cq' => ['label' => 'Chứng nhận CO/CQ', 'category' => 'commercial', 'default' => 'WARN'],
        'percent_100' => ['label' => 'Tuyên bố tuyệt đối 100%', 'category' => 'marketing', 'default' => 'BLOCK'],
        'giao_hang' => ['label' => 'Giao hàng', 'category' => 'commercial', 'default' => 'WARN'],
        'lap_dat' => ['label' => 'Lắp đặt', 'category' => 'commercial', 'default' => 'WARN'],
        'khuyen_mai' => ['label' => 'Khuyến mãi', 'category' => 'commercial', 'default' => 'WARN'],
    ],
];
