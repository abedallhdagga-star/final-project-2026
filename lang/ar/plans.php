<?php

// Plans management (dashboard forms, PlanController, PlanService).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Plan::statusLabel().
    'status' => [
        'active' => 'نشطة',
        'inactive' => 'معطّلة',
    ],

    // The dashboard's add/edit forms and plans table.
    'form' => [
        'add_title' => 'إضافة باقة جديدة',
        'name' => 'اسم الباقة',
        'price' => 'السعر',
        'duration_days' => 'المدة بالأيام',
        'max_freeze_days' => 'أيام التجميد المسموحة',
        'description' => 'الوصف (اختياري)',
        'add' => 'إضافة الباقة',
    ],
    'table' => [
        'title' => 'الباقات',
        'plan' => 'الباقة',
        'description' => 'الوصف',
        'price' => 'السعر',
        'duration' => 'المدة',
        'freeze_days' => 'أيام التجميد',
        'status' => 'الحالة',
        'days' => ':days يوم',
        'empty' => 'لا توجد باقات.',
    ],
    'confirm' => [
        'deactivate' => 'هل تريد تعطيل هذه الباقة؟ لن تظهر في الاشتراكات الجديدة، والاشتراكات الحالية لن تتغير.',
        'delete' => 'هل تريد حذف هذه الباقة نهائياً؟ لا يمكن حذف باقة مرتبطة بأي اشتراك؛ عطّلها بدلاً من ذلك.',
    ],

    // Success flashes (PlanController).
    'flash' => [
        'created' => 'تمت إضافة الباقة بنجاح.',
        'updated' => 'تم تحديث الباقة. الاشتراكات والمدفوعات السابقة لم تتغير.',
        'activated' => 'تم تفعيل الباقة.',
        'deactivated' => 'تم تعطيل الباقة. لن تظهر في الاشتراكات الجديدة، والاشتراكات الحالية لم تتغير.',
        'deleted' => 'تم حذف الباقة.',
    ],

    // Business rule refusals (PlanService).
    'errors' => [
        'already_active' => 'هذه الباقة مفعّلة بالفعل.',
        'already_inactive' => 'هذه الباقة معطّلة بالفعل.',
        'delete_has_subscriptions' => 'لا يمكن حذف هذه الباقة لأنها مرتبطة باشتراكات (حتى المنتهية أو الملغاة). يمكنك تعطيلها بدلاً من حذفها.',
        'delete_has_discounts' => 'لا يمكن حذف هذه الباقة لأنها مرتبطة بخصومات. احذف هذه الخصومات أو غيّر باقتها أولاً، أو عطّل الباقة بدلاً من حذفها.',
    ],

    // Form validation (PlanController::validatePlan).
    'validation' => [
        'name_required' => 'اسم الباقة مطلوب.',
        'name_max' => 'اسم الباقة يجب ألا يزيد عن 255 حرفاً.',
        'description_max' => 'الوصف يجب ألا يزيد عن 1000 حرف.',
        'price_required' => 'السعر مطلوب.',
        'price_numeric' => 'السعر يجب أن يكون رقماً.',
        'price_decimal' => 'السعر يجب أن يحتوي على منزلتين عشريتين على الأكثر.',
        'price_gt' => 'السعر يجب أن يكون أكبر من صفر.',
        'price_max' => 'السعر يجب ألا يزيد عن 99,999,999.99.',
        'duration_required' => 'مدة الباقة مطلوبة.',
        'duration_integer' => 'مدة الباقة يجب أن تكون عدداً صحيحاً من الأيام.',
        'duration_min' => 'مدة الباقة يجب أن تكون يوماً واحداً على الأقل.',
        'duration_max' => 'مدة الباقة يجب ألا تزيد عن 3650 يوماً.',
        'freeze_required' => 'عدد أيام التجميد المسموحة مطلوب.',
        'freeze_integer' => 'أيام التجميد يجب أن تكون عدداً صحيحاً.',
        'freeze_min' => 'أيام التجميد لا يمكن أن تكون سالبة.',
        'freeze_max' => 'أيام التجميد يجب ألا تزيد عن 365 يوماً.',
        'freeze_lte' => 'أيام التجميد يجب ألا تزيد عن مدة الباقة.',
        'string' => 'القيمة المدخلة في هذا الحقل غير صالحة.',
    ],
];
