<?php

// Invoices and payments: pay, cancel invoice and refunds.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Payment::statusLabel(). "refunded" is a legacy value (refunds live
    // in the refunds table) and is shown as such.
    'status' => [
        'unpaid' => 'غير مدفوعة',
        'paid' => 'مدفوعة',
        'refunded' => 'مستردة (حالة قديمة)',
        'cancelled' => 'ملغاة',
    ],

    // Payment::methodLabel(); "none" when an invoice has no method.
    'methods' => [
        'cash' => 'نقداً',
        'card' => 'بطاقة',
        'transfer' => 'تحويل بنكي',
        'none' => 'بدون طريقة دفع',
    ],

    // The dashboard's payments table and row actions.
    'table' => [
        'title' => 'المدفوعات والمستحقات',
        'member' => 'المشترك',
        'amount' => 'المبلغ',
        'status' => 'الحالة',
        'description' => 'البيان',
        'record' => 'تسجيل السداد',
        'refunded' => 'المسترد:',
        'cancelled' => 'ملغاة في :date بواسطة',
        'reason' => 'السبب:',
        'refund' => 'استرداد :amount في :date بواسطة',
        'refund_from' => 'من صندوق:',
        'refund_method' => '· الوسيلة: :method',
        'refund_legacy' => 'الصندوق والوسيلة: غير مسجّلين (استرداد قديم)',
        'refund_receipt' => 'طباعة إيصال الاسترداد',
        'issued_by' => 'أصدرها:',
        'paid_by' => 'سجّل السداد:',
        'paid_at' => 'في :date',
        'payment_receipt' => 'طباعة إيصال الدفع',
        'pay' => 'تأكيد الدفع والتجديد',
        'unpaid' => 'غير مدفوع',
        'frozen_note' => 'الاشتراك مجمّد: لا يمكن تسديد هذه الفاتورة قبل فك التجميد.',
        'cancel' => 'إلغاء الفاتورة',
        'cancel_confirm' => 'هل تريد إلغاء هذه الفاتورة غير المسددة؟ لن تُحذف، ولن تُحسب مستحقاً على المشترك.',
        'cancel_confirm_pending' => 'هل تريد إلغاء هذه الفاتورة غير المسددة؟ لن تُحذف، ولن تُحسب مستحقاً على المشترك. سيُلغى معها اشتراكها المعلّق.',
        'cancel_reason' => 'سبب الإلغاء',
        'cancel_submit' => 'تأكيد إلغاء الفاتورة',
        'paid' => 'مدفوع (:date)',
        'cancelled_short' => 'ملغاة',
        'empty' => 'لا توجد سجلات مالية.',
    ],

    // The dashboard's refund form.
    'refund_form' => [
        'title' => 'استرداد',
        'confirm' => 'هل تريد تسجيل هذا الاسترداد؟ لا يمكن حذفه أو تعديله بعد تسجيله، ولن يُلغى الاشتراك تلقائياً.',
        'amount' => 'المبلغ (الحد الأقصى :max)',
        'source' => 'من صندوق (الموظف الذي خرج المبلغ من درجه)',
        'method' => 'وسيلة الاسترداد',
        'reason' => 'سبب الاسترداد',
        'submit' => 'تأكيد الاسترداد',
    ],

    // Success flashes (PaymentController, RefundController).
    'flash' => [
        'paid' => 'تم تسجيل الدفع وتحديث حالة الاشتراك تلقائياً.',
        'invoice_cancelled' => 'تم إلغاء الفاتورة. لم يُحذف أي سجل.',
        'refunded' => 'تم تسجيل الاسترداد. لم تتغير بيانات الدفعة الأصلية.',
    ],

    // Business rule refusals (SubscriptionService, CancellationService,
    // RefundService).
    'errors' => [
        'already_paid' => 'هذه الدفعة مسددة بالفعل.',
        'cancelled_cannot_pay' => 'هذه الفاتورة ملغاة ولا يمكن تسديدها.',
        'cannot_pay' => 'لا يمكن تسديد هذه الفاتورة.',
        'subscription_frozen' => 'لا يمكن تسديد هذه الفاتورة لأن الاشتراك مجمّد. يجب فك تجميد الاشتراك أولاً ثم تسجيل الدفع.',
        'cancel_paid' => 'لا يمكن إلغاء فاتورة مدفوعة.',
        'already_cancelled' => 'هذه الفاتورة ملغاة بالفعل.',
        'cannot_cancel' => 'لا يمكن إلغاء هذه الفاتورة.',
        'already_processed' => 'تمت معالجة هذا الطلب مسبقاً.',
        'refund_invalid_method' => 'وسيلة الاسترداد غير صالحة.',
        'refund_unpaid' => 'لا يمكن استرداد دفعة غير مسددة.',
        'refund_amount_positive' => 'يجب أن يكون مبلغ الاسترداد أكبر من صفر.',
        'refund_exceeds' => 'مبلغ الاسترداد أكبر من المتبقي القابل للاسترداد من هذه الدفعة (:remaining).',
        'refund_no_permission' => 'لم تعد تملك صلاحية استرداد الدفعات.',
        'refund_source_invalid' => 'الموظف المحدد كمصدر للمبلغ غير موجود أو حسابه معطّل.',
    ],

    // Form validation (RefundController, CancellationReason).
    'validation' => [
        'refund_amount_required' => 'يجب إدخال مبلغ الاسترداد.',
        'refund_amount_numeric' => 'يجب أن يكون مبلغ الاسترداد رقماً.',
        'refund_amount_decimal' => 'يجب ألا يزيد مبلغ الاسترداد عن منزلتين عشريتين.',
        'refund_amount_gt' => 'يجب أن يكون مبلغ الاسترداد أكبر من صفر.',
        'refund_amount_max' => 'مبلغ الاسترداد كبير جداً.',
        'refund_reason_required' => 'يجب كتابة سبب الاسترداد.',
        'refund_reason_string' => 'سبب الاسترداد غير صالح.',
        'refund_reason_max' => 'يجب ألا يتجاوز سبب الاسترداد 500 حرف.',
        'refund_source_required' => 'يجب اختيار الموظف الذي خرج المبلغ من صندوقه.',
        'refund_source_integer' => 'الموظف المحدد غير صالح.',
        'refund_source_exists' => 'الموظف المحدد كمصدر للمبلغ غير موجود أو حسابه معطّل.',
        'refund_method_required' => 'يجب اختيار وسيلة الاسترداد.',
        'refund_method_in' => 'وسيلة الاسترداد غير صالحة.',
        'invalid_request' => 'الطلب غير صالح.',
        'cancel_reason_required' => 'يجب كتابة سبب الإلغاء.',
        'cancel_reason_string' => 'سبب الإلغاء غير صالح.',
        'cancel_reason_max' => 'يجب ألا يتجاوز سبب الإلغاء 500 حرف.',
    ],
];
