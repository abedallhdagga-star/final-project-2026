<?php

// Members: add/edit/status, search and the member details page.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Member::statusLabel().
    'status' => [
        'active' => 'نشط',
        'inactive' => 'معطّل',
    ],

    'deleted_badge' => 'محذوف',
    'not_recorded' => 'غير مسجّل',

    // The dashboard's add form and members table.
    'form' => [
        'add_title' => 'إضافة مشترك جديد',
        'name' => 'اسم المشترك',
        'phone' => 'رقم الجوال',
        'email' => 'البريد الإلكتروني (اختياري)',
        'add' => 'اضافة',
    ],
    'table' => [
        'title' => 'المشتركون وحالة المستحقات',
        'search_link' => 'ابحث عن مشترك بالاسم أو الجوال أو رقم العضوية، واعرض تفاصيله الكاملة',
        'name' => 'الاسم',
        'phone' => 'الجوال',
        'status' => 'الحالة',
        'unpaid' => 'المستحقات غير المدفوعة',
        'unpaid_blocks' => ':amount (يوجد مستحق يمنع التجديد)',
        'no_dues' => 'لا توجد مستحقات',
        'empty' => 'لا يوجد مشتركون حتى الآن.',
    ],
    'confirm' => [
        'deactivate' => 'هل تريد تعطيل هذا المشترك؟ لن يمكن إنشاء اشتراكات أو تجديدات له حتى يُعاد تفعيله.',
        'delete' => 'هل تريد حذف هذا المشترك؟ سيُخفى من القوائم مع الاحتفاظ بسجلاته المالية. لا يمكن حذف من لديه اشتراك نشط أو مجمد أو مستحقات غير مسددة.',
    ],

    // Success flashes (MemberController).
    'flash' => [
        'created' => 'تم إضافة المشترك بنجاح.',
        'updated' => 'تم تحديث بيانات المشترك.',
        'activated' => 'تم تفعيل المشترك.',
        'deactivated' => 'تم تعطيل المشترك. لن يمكن إنشاء اشتراكات أو تجديدات له حتى يُفعّل.',
        'deleted' => 'تم حذف المشترك.',
    ],

    // Business rule refusals (MemberService, SubscriptionService).
    'errors' => [
        'invalid_status' => 'حالة المشترك غير صالحة.',
        'already_active' => 'هذا المشترك مفعّل بالفعل.',
        'already_inactive' => 'هذا المشترك معطّل بالفعل.',
        'delete_has_subscription' => 'لا يمكن حذف مشترك لديه اشتراك نشط أو مجمد أو بانتظار الدفع. يمكنك تعطيله بدلاً من ذلك.',
        'delete_has_dues' => 'لا يمكن حذف مشترك لديه مستحقات غير مسددة بقيمة: :amount',
        'deleted' => 'هذا المشترك محذوف.',
        'inactive' => 'هذا المشترك معطّل. يجب تفعيله قبل إنشاء اشتراك أو تجديده.',
    ],

    // members/index (search).
    'search' => [
        'title' => 'البحث عن المشتركين',
        'query' => 'الاسم أو الجوال أو رقم العضوية',
        'placeholder' => 'مثال: أحمد، 0599، ‎#000123',
        'status' => 'الحالة',
        'filters' => [
            'all' => 'الكل',
            'active' => 'نشط',
            'inactive' => 'معطّل',
            'dues' => 'لديه مستحقات',
        ],
        'show_deleted' => 'عرض المحذوفين',
        'submit' => 'بحث',
        'clear' => 'مسح البحث',
        'help_name' => 'البحث بالاسم يتجاهل الفرق بين (أ إ آ ا) و(ة ه) و(ى ي) و(ؤ و) و(ئ ي) والتشكيل. البحث بالأرقام (3 أرقام أو أكثر) يبحث في الجوال وفي رقم العضوية،',
        'help_number' => 'واكتب ‎#123 أو M-123 للبحث برقم العضوية فقط.',
        'columns' => [
            'number' => 'رقم العضوية',
            'name' => 'الاسم',
            'phone' => 'الجوال',
            'status' => 'الحالة',
            'unpaid' => 'المستحقات غير المسددة',
            'latest' => 'آخر اشتراك',
        ],
        'details' => 'التفاصيل',
        'no_subscription' => 'لا يوجد اشتراك',
        'no_results' => 'لا توجد نتائج مطابقة لـ «:q».',
        'no_filter_results' => 'لا يوجد مشتركون مطابقون لهذا الفلتر.',
        // Search input refusals (MemberController, MemberSearch).
        'too_long' => 'نص البحث طويل جداً، الحد الأقصى :max حرف.',
        'invalid_text' => 'نص البحث غير صالح.',
        'invalid_status' => 'فلتر الحالة غير صالح.',
        'invalid_deleted' => 'خيار عرض المحذوفين غير صالح.',
        'phone_too_short' => 'أدخل :digits أرقام على الأقل للبحث بالجوال، أو اكتب رقم العضوية بالصيغة #123.',
        'name_too_short' => 'أدخل حرفين على الأقل للبحث بالاسم.',
    ],

    // members/show (details).
    'show' => [
        'title' => 'تفاصيل المشترك',
        'back' => 'العودة إلى البحث عن المشتركين',
        'deleted_notice' => 'حُذف هذا المشترك في :date. الصفحة للقراءة فقط، وسجلاته المالية محفوظة كما هي.',
        'number' => 'رقم العضوية',
        'phone' => 'الجوال',
        'email' => 'البريد الإلكتروني',
        'no_email' => 'لا يوجد',
        'status' => 'الحالة',
        'deleted_at' => 'تاريخ الحذف',
        'created_at' => 'تاريخ الإضافة',
        'summary' => 'ملخص المشترك',
        'current' => 'الاشتراك الحالي',
        'current_period' => 'من :from إلى :to',
        'remaining' => 'المتبقي: :days يوم',
        'none' => 'لا يوجد',
        'no_current' => 'لا يوجد اشتراك نشط أو مجمّد أو بانتظار الدفع.',
        'unpaid' => 'المستحقات غير المسددة',
        'unpaid_count' => ':count فاتورة غير مسددة',
        'unpaid_blocks' => 'تمنع إنشاء اشتراك جديد أو تجديد حتى تُسدَّد أو تُلغى.',
        'paid' => 'إجمالي المدفوع',
        'paid_count' => ':count فاتورة مدفوعة',
        'refunded' => 'إجمالي المسترد',
        'refunded_hint' => 'من الفواتير المدفوعة لهذا المشترك',
        'subscriptions' => 'الاشتراكات',
        'subscription_columns' => [
            'plan' => 'الباقة',
            'status' => 'الحالة',
            'starts_at' => 'تاريخ البداية',
            'ends_at' => 'تاريخ النهاية',
            'frozen_days' => 'أيام التجميد',
            'created_by' => 'أنشأه',
            'cancellation' => 'الإلغاء',
        ],
        'frozen_days' => ':used من :max',
        'not_set' => 'غير محدد',
        'cancelled_on' => 'في :date بواسطة :actor',
        'reason' => 'السبب:',
        'no_subscriptions' => 'لا توجد اشتراكات لهذا المشترك.',
        'invoices' => 'الفواتير والمدفوعات والاستردادات',
        'invoice_columns' => [
            'invoice' => 'الفاتورة',
            'amount' => 'المبلغ',
            'duration' => 'المدة',
            'status' => 'الحالة',
            'method' => 'وسيلة الدفع',
            'issued' => 'الإصدار',
            'paid' => 'السداد',
            'cancellation_refunds' => 'الإلغاء والاستردادات',
        ],
        'days' => ':days يوم',
        'issued_by' => 'أصدرها: :actor',
        'paid_by' => 'سجّل السداد: :actor',
        'invoice_cancelled' => 'ملغاة في :date بواسطة :actor',
        'refund' => 'استرداد :amount في :date بواسطة :actor',
        'refund_from' => 'من صندوق: :actor',
        'refund_method' => '· الوسيلة: :method',
        'no_invoices' => 'لا توجد فواتير لهذا المشترك.',
        'timeline' => 'سجل العمليات (الأحدث أولاً)',
        'timeline_note_recorded' => 'يعرض فقط العمليات المسجّلة فعلاً: إنشاء الاشتراك، إصدار الفاتورة، السداد، إلغاء الفاتورة، إلغاء الاشتراك، والاسترداد.',
        'timeline_note_missing' => 'التعطيل والتفعيل والتعديل والتجميد لا يُحفظ لها سجل تاريخي، فلا تظهر هنا. «غير مسجّل» يعني أن المنفذ لم يُحفظ وقت العملية.',
        'timeline_columns' => [
            'time' => 'الوقت',
            'event' => 'العملية',
            'details' => 'التفاصيل',
            'actor' => 'المنفذ',
        ],
        'timeline_invoice' => 'فاتورة #:id',
        'timeline_from' => '· من صندوق: :actor',
        'no_events' => 'لا توجد عمليات مسجّلة لهذا المشترك.',
    ],

    // MemberProfileService::eventLabel().
    'events' => [
        'subscription_created' => 'إنشاء اشتراك',
        'invoice_issued' => 'إصدار فاتورة',
        'invoice_paid' => 'سداد فاتورة',
        'invoice_cancelled' => 'إلغاء فاتورة',
        'subscription_cancelled' => 'إلغاء اشتراك',
        'refund' => 'استرداد',
    ],
];
