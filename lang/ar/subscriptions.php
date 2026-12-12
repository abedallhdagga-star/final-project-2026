<?php

// Subscriptions: create, renew, freeze, unfreeze and cancel.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Subscription::statusLabel(); the stored values stay English.
    'status' => [
        'pending' => 'بانتظار الدفع',
        'active' => 'نشط',
        'frozen' => 'مجمّد',
        'expired' => 'منتهي',
        'cancelled' => 'ملغى',
    ],

    // The dashboard's create form.
    'form' => [
        'title' => 'إنشاء اشتراك جديد',
        'member' => 'اختر المشترك',
        'plan' => 'اختر الباقة',
        'plan_option' => ':name - :price (:days يوم)',
        'no_discount' => 'بدون خصم',
        'all_plans' => 'كل الباقات',
        'discount_note' => 'ملاحظة الخصم (اختيارية)',
        'pay_now' => 'دفع فوري وتفعيل الاشتراك',
        'submit' => 'إنشاء الاشتراك',
    ],

    // The dashboard's subscriptions table and row actions.
    'table' => [
        'title' => 'الاشتراكات',
        'member' => 'المشترك',
        'plan' => 'الباقة',
        'starts_at' => 'تاريخ البداية',
        'ends_at' => 'تاريخ الانتهاء',
        'status' => 'الحالة',
        'frozen_days' => 'أيام التجميد',
        'created_by' => 'أنشأه:',
        'cancelled' => 'ملغى في :date بواسطة',
        'reason' => 'السبب:',
        'renew_discount' => 'خصم التجديد',
        'renew' => 'طلب تجديد',
        'freeze' => 'تجميد',
        'unfreeze' => 'فك التجميد',
        'cancel' => 'إلغاء الاشتراك',
        'cancel_reason' => 'سبب الإلغاء',
        'cancel_submit' => 'تأكيد إلغاء الاشتراك',
        'cancel_confirm' => 'هل تريد إلغاء هذا الاشتراك فوراً؟ ستُلغى معه فواتيره غير المسددة. لن تتغير الدفعات المسددة ولن يُنشأ استرداد تلقائي.',
        'empty' => 'لا توجد اشتراكات مسجلة.',
    ],

    // Success flashes (SubscriptionController). The "_with_discount"
    // variants add the applied discount from the invoice's snapshot.
    'flash' => [
        'created' => 'تم إنشاء الاشتراك بنجاح.',
        'created_with_discount' => 'تم إنشاء الاشتراك بنجاح. طُبّق الخصم «:name» (:value): السعر :price، الخصم :discount، الصافي :net.',
        'renewal_issued' => 'تم إنشاء فاتورة التجديد. سيتجدد الاشتراك تلقائياً فور تسجيل السداد.',
        'renewal_issued_with_discount' => 'تم إنشاء فاتورة التجديد. سيتجدد الاشتراك تلقائياً فور تسجيل السداد. طُبّق الخصم «:name» (:value): السعر :price، الخصم :discount، الصافي :net.',
        'frozen' => 'تم تجميد الاشتراك مؤقتاً.',
        'unfrozen' => 'تم فك التجميد وتعويض أيام التجميد في تاريخ الانتهاء.',
        'cancelled' => 'تم إلغاء الاشتراك. لم تتغير الدفعات المسددة ولم يُنشأ أي استرداد.',
    ],

    // Business rule refusals (SubscriptionService, CancellationService,
    // DiscountCalculator).
    'errors' => [
        'plan_inactive' => 'هذه الباقة معطّلة ولا يمكن الاشتراك فيها.',
        'create_has_dues' => 'لا يمكن إنشاء اشتراك جديد لوجود مستحقات مالية سابقة بقيمة: :amount',
        'method_required' => 'يجب تحديد وسيلة الدفع عند اختيار الدفع الفوري.',
        'renew_has_dues' => 'لا يمكن تجديد الاشتراك لوجود مستحقات سابقة غير مسددة بقيمة: :amount',
        'renew_not_allowed' => 'لا يمكن طلب تجديد لاشتراك مجمد أو ملغى.',
        'freeze_active_only' => 'يمكن تجميد الاشتراكات النشطة فقط.',
        'freeze_limit' => 'تم استنفاذ الحد الأقصى لأيام التجميد المسموحة في هذه الباقة.',
        'not_frozen' => 'هذا الاشتراك ليس في حالة تجميد حالياً.',
        'already_cancelled' => 'هذا الاشتراك ملغى بالفعل.',
        'cancel_expired' => 'لا يمكن إلغاء اشتراك منتهٍ.',
        'cancel_not_allowed' => 'لا يمكن إلغاء هذا الاشتراك.',
        'discount_missing' => 'الخصم المحدد غير موجود.',
        'discount_disabled' => 'هذا الخصم معطّل.',
        'discount_not_valid_today' => 'هذا الخصم غير ساري اليوم.',
        'discount_other_plan' => 'هذا الخصم لا ينطبق على هذه الباقة.',
        'discount_below_cent' => 'قيمة هذا الخصم على سعر الباقة أقل من قرش واحد، فلا يمكن تطبيقه.',
        'discount_not_below_price' => 'قيمة الخصم يجب أن تكون أقل من سعر الباقة (:price).',
    ],
];
