<?php

return [
    'payment-methods' => ['table' => 'fund_payment_methods', 'read' => ['donations.view'], 'create' => 'donations.manage', 'edit' => 'donations.manage', 'search' => 'name_ar', 'global' => true, 'label' => 'طريقة دفع'],
    'fund-news' => ['table' => 'news_items', 'read' => ['news.view'], 'create' => 'news.create', 'edit' => 'news.edit', 'delete' => 'news.delete', 'search' => 'title_ar', 'scope' => 'fund', 'global' => true, 'label' => 'خبر الصندوق'],
    'campaigns' => ['table' => 'donation_campaigns', 'read' => ['donations.view'], 'create' => 'donations.manage', 'edit' => 'donations.manage', 'delete' => 'donations.manage', 'search' => 'title_ar', 'global' => true, 'label' => 'حملة'],
    'achievements' => ['table' => 'fund_showcase_items', 'read' => ['cms.manage'], 'create' => 'cms.manage', 'edit' => 'cms.manage', 'delete' => 'cms.manage', 'search' => 'title_ar', 'scope' => 'achievements', 'global' => true, 'label' => 'إنجاز'],
    'library' => ['table' => 'fund_showcase_items', 'read' => ['cms.manage'], 'create' => 'cms.manage', 'edit' => 'cms.manage', 'delete' => 'cms.manage', 'search' => 'title_ar', 'scope' => 'library', 'global' => true, 'label' => 'عنصر مكتبة'],
    'donations' => ['table' => 'donations', 'read' => ['donations.view'], 'create' => 'donations.manage', 'edit' => 'donations.manage', 'search' => 'donor_name', 'global' => true, 'label' => 'تبرع'],
];
