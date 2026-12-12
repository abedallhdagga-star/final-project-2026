<?php

// Shared interface text (navigation, buttons, pagination, language names).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Top bar: navigation links and the sign-out button.
    'nav' => [
        'dashboard' => 'لوحة التحكم',
        'members_search' => 'البحث عن المشتركين',
        'reports' => 'التقارير المالية',
        'staff' => 'الموظفون',
        'discounts' => 'الخصومات',
        'my_cash_closing' => 'إغلاق صندوقي',
        'subscription_alerts' => 'تنبيهات الاشتراكات',
        'cash_closings_log' => 'سجل إغلاقات الصندوق',
        'password' => 'كلمة المرور',
        'logout' => 'تسجيل الخروج',
    ],

    // The signed-in account's role badge in the top bar.
    'roles' => [
        'admin' => 'مدير',
        'cashier' => 'كاشير',
    ],

    // A missing actor, method or time on an old record.
    'not_recorded' => 'غير مسجّل',

    // Row action buttons shared by the dashboard tables.
    'actions' => [
        'actions' => 'الإجراءات',
        'edit' => 'تعديل',
        'save' => 'حفظ التعديلات',
        'activate' => 'تفعيل',
        'deactivate' => 'تعطيل',
        'delete' => 'حذف',
    ],

    // partials/pagination.
    'pagination' => [
        'label' => 'التنقل بين الصفحات',
        'previous' => 'السابق',
        'next' => 'التالي',
        'summary' => 'صفحة :current من :last (:total سجل)',
    ],

    // Each language's own name, for the language switch (phase E-3).
    'languages' => [
        'ar' => 'العربية',
        'en' => 'English',
    ],

    // LocaleController: a language outside Locale::supported().
    'locale_unsupported' => 'اللغة المحددة غير مدعومة.',
];
