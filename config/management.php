<?php

return [
    'payment-methods' => ['table' => 'fund_payment_methods', 'read' => ['donations.view'], 'create' => 'donations.manage', 'edit' => 'donations.manage', 'search' => 'name_ar', 'global' => true, 'label' => 'طريقة دفع'],
    'fund-news' => ['table' => 'news_items', 'read' => ['news.view'], 'create' => 'news.create', 'edit' => 'news.edit', 'delete' => 'news.delete', 'search' => 'title_ar', 'scope' => 'fund', 'global' => true, 'label' => 'خبر الصندوق'],
    'campaigns' => ['table' => 'donation_campaigns', 'read' => ['donations.view'], 'create' => 'donations.manage', 'edit' => 'donations.manage', 'delete' => 'donations.manage', 'search' => 'title_ar', 'global' => true, 'label' => 'حملة'],
    'donations' => ['table' => 'donations', 'read' => ['donations.view'], 'create' => 'donations.manage', 'edit' => 'donations.manage', 'search' => 'donor_name', 'global' => true, 'label' => 'تبرع'],
];
