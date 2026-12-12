<?php

// Staff accounts (staff page, StaffController, StaffService). Role names
// are common.roles.*.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'الموظفون',
    'note' => [
        'never_deleted' => 'لا يُحذف أي حساب نهائياً؛ يُعطَّل بدلاً من ذلك، ويبقى اسمه ظاهراً على العمليات التي نفّذها.',
        'sessions' => 'تعطيل الحساب أو تعيين كلمة مرور جديدة له يُنهي كل جلساته فوراً. الموظف الذي يُعيَّن له حساب أو كلمة مرور يجب أن يغيّرها عند الدخول التالي.',
    ],
    'form' => [
        'add_title' => 'إضافة موظف',
        'name' => 'الاسم',
        'email' => 'البريد الإلكتروني',
        'role' => 'الدور',
        'temporary_password' => 'كلمة مرور مؤقتة (:min أحرف على الأقل)',
        'confirm_password' => 'تأكيد كلمة المرور',
        'create' => 'إنشاء الحساب',
        'save' => 'حفظ',
        'new_password_title' => 'كلمة مرور جديدة',
        'new_password' => 'كلمة المرور الجديدة',
        'set_password' => 'تعيين',
        'set_password_confirm' => 'سيتم إنهاء كل جلسات هذا الحساب. متابعة؟',
        'deactivate_confirm' => 'تعطيل هذا الحساب وإنهاء جلساته؟',
        'reactivate' => 'إعادة تفعيل',
    ],
    'table' => [
        'name' => 'الاسم',
        'email' => 'البريد الإلكتروني',
        'role' => 'الدور',
        'status' => 'الحالة',
        'actions' => 'إجراءات',
        'you' => 'أنت',
        'active' => 'فعّال',
        'must_change' => 'يجب تغيير كلمة المرور عند الدخول التالي',
        'inactive' => 'معطّل',
        'since' => 'منذ :date',
        'by' => 'بواسطة',
    ],

    // Success flashes (StaffController).
    'flash' => [
        'created' => 'تم إنشاء الحساب. سيُطلب من الموظف تغيير كلمة المرور عند أول تسجيل دخول.',
        'updated' => 'تم حفظ بيانات الموظف.',
        'reactivated' => 'تمت إعادة تفعيل الحساب.',
        'deactivated' => 'تم تعطيل الحساب وإنهاء جلساته.',
        'password_reset' => 'تم تعيين كلمة مرور جديدة وإنهاء جلسات الحساب. سيُطلب من الموظف تغييرها عند الدخول التالي.',
    ],

    // Business rule refusals (StaffService).
    'errors' => [
        'email_taken' => 'هذا البريد الإلكتروني مستخدم لحساب آخر.',
        'self_demote' => 'لا يمكنك تخفيض دورك بنفسك.',
        'last_admin_demote' => 'لا يمكن تخفيض دور آخر مدير فعّال إلى كاشير.',
        'already_active' => 'هذا الحساب فعّال بالفعل.',
        'already_inactive' => 'هذا الحساب معطّل بالفعل.',
        'self_deactivate' => 'لا يمكنك تعطيل حسابك بنفسك.',
        'last_admin_deactivate' => 'لا يمكن تعطيل آخر مدير فعّال.',
        'no_permission' => 'لم تعد تملك صلاحية إدارة الموظفين.',
        'missing' => 'لم يعد هذا الحساب موجوداً.',
        'invalid_role' => 'الدور غير صالح.',
    ],

    // Form validation (StaffController::messages()).
    'validation' => [
        'name_required' => 'يجب إدخال اسم الموظف.',
        'name_max' => 'الاسم طويل جداً.',
        'email_required' => 'يجب إدخال البريد الإلكتروني.',
        'email_email' => 'البريد الإلكتروني غير صالح.',
        'email_max' => 'البريد الإلكتروني طويل جداً.',
        'email_unique' => 'هذا البريد الإلكتروني مستخدم لحساب آخر.',
        'role_required' => 'يجب اختيار الدور.',
        'role_in' => 'الدور غير صالح.',
        'invalid_request' => 'الطلب غير صالح.',
    ],
];
