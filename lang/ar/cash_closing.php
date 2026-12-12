<?php

// Daily cash closing (cash-closing/*, CashClosingController,
// CashClosingService). Role names are common.roles.*.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Closing statuses (submitted → approved).
    'status' => [
        'submitted' => 'بانتظار الاعتماد',
        'approved' => 'معتمد',
    ],

    // Drawer methods; "unspecified" is an operation with no method.
    'methods' => [
        'cash' => 'نقداً',
        'card' => 'بطاقة',
        'transfer' => 'تحويل بنكي',
        'unspecified' => 'وسيلة غير محددة',
    ],

    'none' => 'لا يوجد',
    'details' => 'التفاصيل',
    'empty' => 'لا توجد إغلاقات بعد.',

    // partials/close-form (blind count). ":date" in the confirm text is
    // filled in the browser with the chosen day.
    'form' => [
        'confirm' => 'هل تريد إغلاق الصندوق ليوم :date؟ لا يمكن تعديل الإغلاق أو إعادته بعد تنفيذه.',
        'business_date' => 'يوم العمل',
        'counted_cash' => 'المبلغ النقدي المعدود في الدرج',
        'notes' => 'ملاحظة (اختيارية)',
    ],

    // cash-closing/own (the signed-in staff member's drawer).
    'own' => [
        'title' => 'إغلاق الصندوق',
        'not_configured' => 'لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق بعد، فلا يمكن الإغلاق الآن. تواصل مع المدير.',
        'open_operations' => 'عمليات صندوقك غير المغلقة',
        'counts_only' => 'العدد فقط: يظهر المبلغ المتوقع بعد إدخال ما عددته وإغلاق الصندوق.',
        'method' => 'الوسيلة',
        'payments_received' => 'دفعات مستلمة',
        'refunds_from_drawer' => 'استردادات من صندوقك',
        'last_closed' => 'آخر يوم أُغلق: :date',
        'start_date' => 'بداية النظام: :date',
        'close_title' => 'إغلاق الصندوق',
        'close_help' => 'عُدّ النقد في الدرج وأدخل المبلغ. تُغلق الأيام بالترتيب، الأقدم أولاً.',
        'close_button' => 'إغلاق الصندوق',
        'history' => 'إغلاقاتي السابقة',
    ],

    // cash-closing/index (admins: every drawer and closing).
    'index' => [
        'title' => 'إغلاقات الصندوق',
        'not_configured' => 'لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق (CASH_CLOSING_START_DATE)، فلا يمكن لأحد الإغلاق حتى يُضبط.',
        'start_date' => 'بداية النظام: :date. العمليات قبل هذا التاريخ لا تدخل أي إغلاق.',
        'drawers' => 'صناديق الموظفين',
        'staff' => 'الموظف',
        'status' => 'الحالة',
        'active' => 'فعّال',
        'inactive' => 'معطّل',
        'open_count' => 'عمليات غير مغلقة',
        'last_closed' => 'آخر يوم أُغلق',
        'close_for' => 'إغلاق نيابة عنه',
        'close' => 'إغلاق الصندوق',
        'close_button_for' => 'إغلاق صندوق :name',
        'closings' => 'الإغلاقات',
        'owner' => 'صاحب الصندوق',
        'closed_by' => 'أغلقه',
        'difference_adjusted' => 'الفرق بعد التصحيح',
    ],

    // Columns shared by the closings tables.
    'columns' => [
        'business_date' => 'يوم العمل',
        'expected' => 'المتوقع نقداً',
        'counted' => 'المعدود',
        'difference' => 'الفرق',
        'status' => 'الحالة',
    ],

    // cash-closing/show (one closing).
    'show' => [
        'title' => 'إغلاق الصندوق :date',
        'heading' => 'إغلاق الصندوق ليوم :date',
        'owner' => 'صاحب الصندوق:',
        'closed_by' => 'أغلقه:',
        'closed_at' => 'في :date (بتوقيت :zone)',
        'status' => 'الحالة: :status',
        'approved_by' => 'اعتمده:',
        'approved_at' => 'في :date',
        'notes' => 'ملاحظة:',
        'expected' => 'النقد المتوقع في الدرج',
        'expected_hint' => 'الدفعات النقدية ناقص الاستردادات النقدية',
        'counted' => 'النقد المعدود',
        'difference' => 'الفرق (عجز أو زيادة)',
        'difference_adjusted' => 'الفرق بعد التصحيح',
        'by_method' => 'المجاميع حسب الوسيلة',
        'method' => 'الوسيلة',
        'received' => 'المستلم',
        'refunded' => 'المسترد من الصندوق',
        'net' => 'الصافي',
        'operations' => 'العمليات (:payments دفعة، :refunds استرداد)',
        'operations_late' => 'العمليات (:payments دفعة، :refunds استرداد, منها :late متأخرة من أيام سابقة)',
        'type' => 'النوع',
        'member' => 'المشترك',
        'amount' => 'المبلغ',
        'time' => 'الوقت (:zone)',
        'notes_column' => 'ملاحظات',
        'payment' => 'دفعة #:id',
        'refund' => 'استرداد #:id',
        'late' => 'متأخرة من يوم سابق',
        'refunded_by' => 'نفّذه:',
        'no_items' => 'لا توجد عمليات في هذا الإغلاق.',
        'adjustments' => 'قيود التصحيح',
        'reason' => 'السبب',
        'added_by' => 'أضافه',
        'no_adjustments' => 'لا توجد قيود تصحيح.',
        'approve_title' => 'اعتماد الإغلاق',
        'self_approval_blocked' => 'هذا إغلاق صندوقك، ويوجد مدير فعّال آخر، فيجب أن يعتمده مدير آخر.',
        'approve_confirm' => 'هل تريد اعتماد هذا الإغلاق؟ لا يمكن التراجع عن الاعتماد.',
        'approve' => 'اعتماد الإغلاق',
        'adjustment_title' => 'إضافة قيد تصحيح',
        'adjustment_help' => 'يُضاف المبلغ (موجباً أو سالباً) إلى فرق الإغلاق، ولا يتغير الإغلاق نفسه.',
        'adjustment_confirm' => 'هل تريد إضافة قيد التصحيح؟ لا يمكن تعديله أو حذفه بعد إضافته.',
        'adjustment_amount' => 'المبلغ',
        'adjustment_reason' => 'السبب',
        'adjustment_submit' => 'إضافة القيد',
    ],

    // Success flashes (CashClosingController).
    'flash' => [
        'closed' => 'تم إغلاق الصندوق. لا يمكن تعديل هذا الإغلاق.',
        'approved' => 'تم اعتماد الإغلاق. لا يمكن تعديله بعد الآن.',
        'adjustment_added' => 'تمت إضافة قيد التصحيح. بقي الإغلاق الأصلي كما هو.',
    ],

    // Business rule refusals (CashClosingService).
    'errors' => [
        'not_allowed_for_other' => 'لا تملك صلاحية إغلاق صندوق موظف آخر.',
        'not_configured' => 'لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق بعد (CASH_CLOSING_START_DATE). تواصل مع المدير.',
        'invalid_date' => 'تاريخ يوم العمل غير صالح.',
        'before_start' => 'لا يمكن إغلاق يوم قبل تاريخ بدء نظام إغلاق الصندوق (:date).',
        'future_day' => 'لا يمكن إغلاق يوم لم يأتِ بعد.',
        'negative_count' => 'لا يمكن أن يكون المبلغ المعدود سالباً.',
        'already_processed' => 'تمت معالجة هذا الطلب مسبقاً.',
        'already_closed' => 'تم إغلاق صندوق هذا اليوم بالفعل، ولا يمكن إغلاقه مرة أخرى.',
        'older_than_last' => 'لا يمكن إغلاق يوم أقدم من آخر يوم أُغلق لهذا الصندوق (:date).',
        'close_earlier_first' => 'يجب إغلاق يوم :date أولاً، ففيه عمليات لم تُغلق بعد.',
        'changed_during_close' => 'تغيّرت عمليات الصندوق أثناء الإغلاق، ولم يُحفظ شيء. أعد المحاولة.',
        'self_approval' => 'لا يمكنك اعتماد إغلاق صندوقك بنفسك ما دام هناك مدير فعّال آخر. يجب أن يعتمده مدير آخر.',
        'approve_admin_only' => 'اعتماد الإغلاق للمدير فقط.',
        'approve_no_permission' => 'لم تعد تملك صلاحية اعتماد الإغلاق.',
        'already_approved' => 'هذا الإغلاق معتمد بالفعل.',
        'adjustment_admin_only' => 'إضافة قيد تصحيح للمدير فقط.',
        'adjustment_zero' => 'يجب ألا يكون مبلغ التصحيح صفراً.',
        'adjustment_reason' => 'يجب كتابة سبب التصحيح.',
        'adjustment_no_permission' => 'لم تعد تملك صلاحية إضافة قيد تصحيح.',
        'closer_inactive' => 'لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.',
        'closer_no_permission' => 'لم تعد تملك صلاحية إغلاق الصندوق.',
        'closer_not_for_other' => 'لم تعد تملك صلاحية إغلاق صندوق موظف آخر.',
    ],

    // Form validation (CashClosingController).
    'validation' => [
        'adjustment_amount_required' => 'يجب إدخال مبلغ التصحيح.',
        'adjustment_amount_numeric' => 'يجب أن يكون مبلغ التصحيح رقماً.',
        'adjustment_amount_decimal' => 'يجب ألا يزيد مبلغ التصحيح عن منزلتين عشريتين.',
        'adjustment_amount_not_zero' => 'يجب ألا يكون مبلغ التصحيح صفراً.',
        'adjustment_amount_too_large' => 'مبلغ التصحيح كبير جداً.',
        'adjustment_reason_required' => 'يجب كتابة سبب التصحيح.',
        'adjustment_reason_string' => 'سبب التصحيح غير صالح.',
        'adjustment_reason_max' => 'يجب ألا يتجاوز سبب التصحيح 500 حرف.',
        'business_date_required' => 'يجب اختيار يوم العمل.',
        'business_date_format' => 'تاريخ يوم العمل غير صالح.',
        'counted_required' => 'يجب إدخال المبلغ النقدي المعدود في الدرج.',
        'counted_numeric' => 'يجب أن يكون المبلغ المعدود رقماً.',
        'counted_decimal' => 'يجب ألا يزيد المبلغ المعدود عن منزلتين عشريتين.',
        'counted_min' => 'لا يمكن أن يكون المبلغ المعدود سالباً.',
        'counted_max' => 'المبلغ المعدود كبير جداً.',
        'notes_string' => 'الملاحظة غير صالحة.',
        'notes_max' => 'يجب ألا تتجاوز الملاحظة 500 حرف.',
        'invalid_request' => 'الطلب غير صالح.',
    ],
];
