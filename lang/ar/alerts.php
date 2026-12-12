<?php

// Subscription alerts (subscription-alerts/index, SubscriptionAlertController).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'تنبيهات الاشتراكات',
    'note_days' => 'الأيام محسوبة بتوقيت :zone (:timezone)، واليوم :today.',
    'note_access' => 'المشترك يحتفظ بالدخول طوال يوم انتهاء اشتراكه. هذه الصفحة للعرض فقط؛ التجديد يتم من لوحة التحكم.',
    'ending_title' => 'اشتراكات تنتهي خلال :days أيام',
    'period' => 'المدة',
    'days_option' => ':days أيام',
    'show' => 'عرض',
    'ending_label' => 'اشتراكات تنتهي قريباً',
    'columns' => [
        'number' => 'رقم العضوية',
        'member' => 'المشترك',
        'phone' => 'الجوال',
        'plan' => 'الباقة',
        'ends_at' => 'تاريخ الانتهاء',
        'remaining' => 'المتبقي',
        'since' => 'منذ',
        'notes' => 'ملاحظات',
    ],
    'ends_today' => 'ينتهي اليوم',
    'days_left' => ':days أيام',
    'days_since' => ':days يوم',
    'badges' => [
        'inactive' => 'معطّل',
        'later' => 'لديه اشتراك لاحق',
        'pending' => 'لديه اشتراك بانتظار الدفع',
        'unpaid_renewal' => 'تجديد بانتظار الدفع',
        'awaiting_expiry' => 'بانتظار التحديث التلقائي',
    ],
    'member_details' => 'تفاصيل المشترك',
    'ending_empty' => 'لا توجد اشتراكات تنتهي خلال :days أيام.',
    'ended_title' => 'اشتراكات انتهت خلال آخر :days يوماً ولم تُجدَّد',
    'ended_note' => 'يظهر آخر اشتراك منتهٍ لكل مشترك ليس لديه اشتراك ساري أو مجمّد. فاتورة التجديد غير المسددة أو الاشتراك بانتظار الدفع لا يُعدّان تجديداً.',
    'ended_label' => 'اشتراكات انتهت ولم تجدد',
    'ended_empty' => 'لا توجد اشتراكات انتهت خلال آخر :days يوماً دون تجديد.',

    // Filter validation (SubscriptionAlertController).
    'validation' => [
        'days_in' => 'مدة التنبيه غير صالحة. الخيارات المتاحة: 3 أو 7 أو 14 يوماً.',
        'page' => 'رقم الصفحة غير صالح.',
    ],
];
