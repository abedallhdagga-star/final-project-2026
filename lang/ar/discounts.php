<?php

// The discount catalogue (discounts/index, DiscountController,
// DiscountService, Discount).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'الخصومات',

    // Discount::typeLabel() / typeLabels().
    'types' => [
        'percent' => 'نسبة مئوية',
        'fixed' => 'مبلغ ثابت',
    ],

    // Discount::availabilityLabel(), on a local business date.
    'availability' => [
        'available' => 'متاح اليوم',
        'upcoming' => 'لم يبدأ',
        'expired' => 'منتهٍ',
        'inactive' => 'معطّل',
    ],

    'note' => [
        'catalogue' => 'هذه قائمة الخصومات المعتمدة. يختار الموظف الخصم المتاح عند إنشاء اشتراك أو طلب تجديد، وتحتفظ كل فاتورة بنسخة ثابتة منه.',
        'used' => 'الخصم المستخدم في فواتير لا يتغير نوعه أو قيمته أو باقته ولا يُحذف، ويمكن تعديل اسمه وتواريخه وملاحظاته وتعطيله.',
        'receipt_warning' => 'تنبيه: اسم الخصم يُطبع على إيصال العميل كما هو وقت إصدار الفاتورة، فاختر اسماً مناسباً للعميل.',
        'receipt_notes' => 'الملاحظات لا تظهر على الإيصال.',
        'limits' => 'النسبة أقل من 100% بمنزلتين عشريتين على الأكثر، والمبلغ الثابت لباقة محددة يجب أن يكون أقل من سعرها.',
        'dates' => 'التواريخ بتوقيت فلسطين وتشمل يومي البداية والانتهاء. لإيقاف خصم استخدم التعطيل.',
    ],

    'form' => [
        'add_title' => 'إضافة خصم',
        'name' => 'اسم الخصم',
        'type' => 'النوع',
        'percent_new' => 'النسبة % (للخصم بالنسبة المئوية)',
        'percent' => 'النسبة %',
        'fixed_new' => 'المبلغ :currency (للخصم بمبلغ ثابت)',
        'fixed' => 'المبلغ :currency',
        'plan' => 'الباقة',
        'all_plans' => 'كل الباقات',
        'plan_option' => ':name - :price',
        'plan_option_inactive' => ':name - :price (معطّلة)',
        'from_optional' => 'من تاريخ (اختياري)',
        'until_optional' => 'حتى تاريخ (اختياري)',
        'notes_optional' => 'ملاحظات (اختياري)',
        'from' => 'من تاريخ',
        'until' => 'حتى تاريخ',
        'notes' => 'ملاحظات',
        'add' => 'إضافة الخصم',
        'save' => 'حفظ',
        'used_locked' => 'هذا الخصم مستخدم في فواتير: لا يمكن تغيير نوعه أو قيمته أو باقته.',
    ],

    'table' => [
        'number' => 'الرقم',
        'name' => 'الاسم',
        'type' => 'النوع',
        'value' => 'القيمة',
        'plan' => 'الباقة',
        'validity' => 'الصلاحية',
        'status_today' => 'الحالة اليوم',
        'log' => 'السجل',
        'actions' => 'إجراءات',
        'used' => 'مستخدم',
        'plan_inactive' => 'معطّلة',
        'all_plans' => 'كل الباقات',
        'from' => 'من :date',
        'until' => 'حتى :date',
        'open' => 'مفتوح',
        'created' => 'أنشأه :actor في :date',
        'updated' => 'آخر تعديل: :actor في :date',
        'delete_confirm' => 'حذف هذا الخصم نهائياً؟',
        'empty' => 'لا توجد خصومات بعد.',
    ],

    // Success flashes (DiscountController).
    'flash' => [
        'created' => 'تمت إضافة الخصم. يظهر عند إصدار الفواتير ما دام مفعّلاً وضمن تاريخه.',
        'updated' => 'تم تحديث الخصم.',
        'activated' => 'تم تفعيل الخصم.',
        'deactivated' => 'تم تعطيل الخصم.',
        'deleted' => 'تم حذف الخصم.',
    ],

    // Business rule refusals (DiscountService).
    'errors' => [
        'used_value_locked' => 'لا يمكن تغيير نوع الخصم أو قيمته أو باقته بعد استخدامه في فواتير. أنشئ خصماً جديداً بدلاً من ذلك.',
        'already_active' => 'هذا الخصم مفعّل بالفعل.',
        'already_inactive' => 'هذا الخصم معطّل بالفعل.',
        'used_delete' => 'لا يمكن حذف خصم استُخدم في فواتير. يمكنك تعطيله بدلاً من حذفه.',
        'plan_missing' => 'الباقة المحددة غير موجودة.',
        'fixed_not_below_price' => 'قيمة الخصم الثابت يجب أن تكون أقل من سعر الباقة (:price).',
        'ended' => 'تاريخ انتهاء الخصم مضى. اختر اليوم أو تاريخاً لاحقاً، أو عطّل الخصم بدلاً من ذلك.',
    ],

    // Form validation (DiscountController).
    'validation' => [
        'status_required' => 'حالة الخصم مطلوبة.',
        'status_boolean' => 'حالة الخصم غير صالحة.',
        'name_required' => 'اسم الخصم مطلوب.',
        'name_max' => 'اسم الخصم يجب ألا يزيد عن 100 حرف.',
        'type_required' => 'نوع الخصم مطلوب.',
        'type_in' => 'نوع الخصم غير صالح.',
        'percent_required' => 'النسبة مطلوبة للخصم بالنسبة المئوية.',
        'percent_prohibited' => 'لا تُدخل نسبة لخصم بمبلغ ثابت.',
        'percent_numeric' => 'النسبة يجب أن تكون رقماً.',
        'percent_decimal' => 'النسبة يجب أن تحتوي على منزلتين عشريتين على الأكثر.',
        'percent_regex' => 'النسبة يجب أن تُكتب بالأرقام فقط، مثل 10 أو 12.5.',
        'percent_gt' => 'النسبة يجب أن تكون أكبر من صفر.',
        'percent_lt' => 'النسبة يجب أن تكون أقل من 100%.',
        'fixed_required' => 'المبلغ مطلوب للخصم بمبلغ ثابت.',
        'fixed_prohibited' => 'لا تُدخل مبلغاً لخصم بالنسبة المئوية.',
        'fixed_numeric' => 'المبلغ يجب أن يكون رقماً.',
        'fixed_decimal' => 'المبلغ يجب أن يحتوي على منزلتين عشريتين على الأكثر.',
        'fixed_regex' => 'المبلغ يجب أن يُكتب بالأرقام فقط، مثل 20 أو 20.50.',
        'fixed_gt' => 'المبلغ يجب أن يكون أكبر من صفر.',
        'fixed_max' => 'المبلغ يجب ألا يزيد عن 99,999,999.99.',
        'plan_integer' => 'الباقة المحددة غير صالحة.',
        'plan_exists' => 'الباقة المحددة غير موجودة.',
        'from_format' => 'تاريخ البداية يجب أن يكون بالصيغة YYYY-MM-DD.',
        'until_format' => 'تاريخ الانتهاء يجب أن يكون بالصيغة YYYY-MM-DD.',
        'until_after' => 'تاريخ الانتهاء يجب أن يكون في يوم البداية أو بعده.',
        'notes_max' => 'الملاحظات يجب ألا تزيد عن 500 حرف.',
        'string' => 'القيمة المدخلة في هذا الحقل غير صالحة.',
    ],
];
