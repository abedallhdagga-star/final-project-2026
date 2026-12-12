<?php

// The dashboard page: title and summary cards. The forms and tables use
// the members, plans, subscriptions and payments files.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'إدارة الاشتراكات',
    'heading' => 'ادارة اشتراكات',
    'summary' => 'ملخص',
    'stats' => [
        'members' => 'عدد المشتركين',
        'active' => 'الاشتراكات النشطة',
        'active_hint' => 'من أصل :total اشتراك (مجمدة: :frozen، بانتظار الدفع: :pending)',
        'ending_soon' => 'اشتراكات تنتهي خلال :days أيام',
        'alerts' => 'تنبيهات الاشتراكات',
        'unpaid' => 'المستحقات غير المدفوعة',
        'unpaid_hint' => ':count فاتورة',
        'paid' => 'إجمالي الدفعات المسددة قبل الاستردادات',
        'paid_hint' => ':count دفعة',
        'net' => 'صافي الإيراد',
        'net_hint' => 'المسدد ناقص الاستردادات (:refunded)',
        'reports' => 'التقارير المالية',
    ],
];
