<?php

// Financial reports page and CSV export.
// The same keys must exist in lang/ar and lang/en (tests check it).
// Only labels are translated: amounts, counts, dates (Y-m-d) and plan
// names stay as they are, in both languages.
return [
    'title' => 'التقارير المالية',

    // ReportController::typeLabel() / typeLabels().
    'types' => [
        'day' => 'يومي',
        'month' => 'شهري',
        'year' => 'سنوي',
    ],

    // The first column of the period table.
    'period_units' => [
        'day' => 'اليوم',
        'month' => 'الشهر',
        'year' => 'السنة',
    ],

    'filters' => [
        'type' => 'نوع التقرير',
        'from' => 'من تاريخ',
        'to' => 'إلى تاريخ',
        'show' => 'عرض التقرير',
        'download_csv' => 'تنزيل CSV',
        'limits' => 'الحد الأقصى: سنة واحدة للتقرير اليومي، وعشر سنوات للتقرير الشهري والسنوي. الأيام والأشهر محسوبة بتوقيت :zone (:timezone) مع التوقيت الصيفي.',
    ],

    'note' => [
        'revenue' => 'الإيراد يُحسب بتاريخ السداد، والاستردادات تُخصم في فترة تاريخ الاسترداد وتُنسب إلى باقة الدفعة الأصلية وطريقة دفعها. الفواتير الملغاة لا تدخل في الإيراد ولا في غير المدفوع.',
        'plan_names' => 'أسماء الباقات المعروضة هي أسماؤها الحالية؛ تغيير اسم باقة قد يغيّر الاسم الظاهر في التقارير السابقة، لكنه لا يغيّر المبالغ.',
        // ReportController::discountNote(): on the page and in the CSV.
        'discounts' => 'السعر الأصلي والخصومات مأخوذة من نسخة الخصم المحفوظة مع كل فاتورة وقت إصدارها، وتُحسب بتاريخ سداد الفاتورة. الفواتير التي لا تحمل خصماً، ومنها الفواتير القديمة، يُحسب سعرها الأصلي مساوياً لمبلغها. المسدد هو المبلغ بعد الخصم، والاسترداد لا يعكس الخصم.',
    ],

    'anomalies' => [
        'title' => 'سجلات مستبعدة من الحساب (:count)',
        'explain' => 'لم تُحتسب في أي رقم في هذه الصفحة ولم تُعدَّل.',
        // ReportController::anomalyLabels().
        'legacy_refunded' => 'دفعات قديمة بحالة "مسترد" (حالة لم تعد مستخدمة)',
        'paid_without_date' => 'دفعات مسددة بدون تاريخ سداد',
        'refunds_of_excluded' => 'استردادات على دفعات مستبعدة',
    ],

    'discount_alert' => [
        'title' => 'تنبيه الخصومات',
        // ReportController::discountMismatchLabel(): on the page and in the CSV.
        'mismatch' => 'دفعات مسددة بنسخة خصم لا تطابق الفاتورة (مبلغها محسوب في المسدد، وخصمها غير محسوب)',
    ],

    'stats' => [
        'summary' => 'ملخص الفترة',
        'list_total' => 'إجمالي السعر الأصلي',
        'list_hint' => 'قبل الخصومات، لـ :count دفعة',
        'discount_total' => 'إجمالي الخصومات',
        'discount_hint' => 'على :count دفعة مخصومة',
        'paid_total' => 'إجمالي المسدد (بعد الخصم)',
        'paid_hint' => ':count دفعة',
        'refund_total' => 'إجمالي الاستردادات',
        'refund_hint' => ':count استرداد',
        'net' => 'صافي الإيراد',
        'net_hint' => 'المسدد ناقص الاستردادات',
        'unpaid_now' => 'غير المدفوع حالياً',
        'unpaid_now_hint' => ':count فاتورة مستحقة الآن (كل الفترات)',
        'unpaid_issued' => 'صادرة في الفترة وغير مدفوعة',
        'invoices_hint' => ':count فاتورة',
        'cancelled' => 'الفواتير الملغاة',
        'cancelled_hint' => ':count فاتورة حسب تاريخ الإلغاء',
    ],

    'table' => [
        // :type is a types.* label.
        'heading' => 'التقرير :type من :from إلى :to',
        'payments' => 'دفعات',
        'list' => 'السعر الأصلي',
        'discounts' => 'الخصومات',
        'paid' => 'المسدد (بعد الخصم)',
        'refunds_count' => 'استردادات',
        'refunds' => 'الاستردادات',
        'net' => 'الصافي',
        'cancelled_count' => 'ملغاة',
        'cancelled_amount' => 'مبلغ الملغاة',
        'total' => 'الإجمالي',
        'partial_period' => [
            'month' => 'إذا بدأت الفترة أو انتهت في منتصف الشهر، فإن أول وآخر الشهر يشملان الأيام داخل الفترة فقط.',
            'year' => 'إذا بدأت الفترة أو انتهت في منتصف السنة، فإن أول وآخر السنة يشملان الأيام داخل الفترة فقط.',
        ],
        'by_plan' => 'حسب الباقة',
        'by_method' => 'حسب طريقة الدفع',
        'plan' => 'الباقة',
        'method' => 'طريقة الدفع',
        'no_plan' => 'بدون باقة',
        // A plan whose row is gone (shown with its id).
        'plan_number' => 'باقة #:id',
        'empty' => 'لا توجد دفعات أو استردادات في هذه الفترة.',
    ],

    // ReportController::csvRows(). Dates stay Y-m-d and money cells numeric.
    'csv' => [
        'title' => 'التقرير المالي',
        'from' => 'من',
        'to' => 'إلى',
        'timezone' => 'المنطقة الزمنية',
        'note' => 'ملاحظة',
        'plan_names' => 'أسماء الباقات هي أسماؤها الحالية؛ تغيير اسم باقة قد يغيّر الاسم الظاهر في التقارير السابقة دون أن يغيّر المبالغ.',
        'period' => 'الفترة',
        'paid_count' => 'عدد الدفعات المسددة',
        'discounted_count' => 'عدد الدفعات بخصم',
        'list' => 'السعر الأصلي',
        'discounts' => 'الخصومات',
        'paid' => 'المسدد (بعد الخصم)',
        'refund_count' => 'عدد الاستردادات',
        'refunds' => 'الاستردادات',
        'net' => 'الصافي',
        'cancelled_count' => 'عدد الفواتير الملغاة',
        'cancelled_amount' => 'مبلغ الفواتير الملغاة',
        'total' => 'الإجمالي',
        'unpaid' => 'غير المدفوع',
        'invoice_count' => 'عدد الفواتير',
        'amount' => 'المبلغ',
        'unpaid_now' => 'المستحق حالياً',
        'unpaid_issued' => 'صادرة في الفترة وما زالت غير مدفوعة',
        'plan' => 'الباقة',
        'method' => 'طريقة الدفع',
        'excluded' => 'سجلات مستبعدة من الحساب',
        'count' => 'العدد',
        'discount_alerts' => 'تنبيهات الخصومات',
    ],

    'validation' => [
        'type_in' => 'نوع التقرير غير صالح.',
        'from_format' => 'تاريخ البداية غير صالح، استخدم الصيغة سنة-شهر-يوم.',
        'to_format' => 'تاريخ النهاية غير صالح، استخدم الصيغة سنة-شهر-يوم.',
        'from_min' => 'تاريخ البداية يجب أن يكون في 2000 أو بعدها.',
        'to_max' => 'تاريخ النهاية يجب أن يكون في 2100 أو قبلها.',
        'to_before_from' => 'تاريخ النهاية يجب ألا يكون قبل تاريخ البداية.',
        'daily_too_long' => 'لا يمكن أن يتجاوز التقرير اليومي سنة واحدة. اختر فترة أقصر أو استخدم التقرير الشهري.',
        'long_too_long' => 'لا يمكن أن يتجاوز التقرير الشهري أو السنوي عشر سنوات. اختر فترة أقصر.',
    ],
];
