<?php

// Sign-in, sign-out and forced password change pages.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // auth/login and Auth\LoginController (also the deactivated-account sign-out).
    'login' => [
        'title' => 'تسجيل الدخول - إدارة الاشتراكات',
        'heading' => 'تسجيل دخول الموظفين',
        'email' => 'البريد الإلكتروني',
        'password' => 'كلمة المرور',
        'remember' => 'تذكرني',
        'submit' => 'دخول',
        'throttled' => 'محاولات دخول كثيرة. حاول مرة أخرى بعد :seconds ثانية.',
        'failed' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
        'deactivated' => 'تم تعطيل هذا الحساب. تواصل مع المدير.',
    ],

    // account/password, AccountPasswordController and the password messages shared with the staff forms.
    'password' => [
        'title' => 'تغيير كلمة المرور',
        'must_change' => 'عُيّنت لك كلمة مرور من المدير. يجب اختيار كلمة مرور جديدة قبل متابعة العمل.',
        'current' => 'كلمة المرور الحالية',
        'new' => 'كلمة المرور الجديدة (:min أحرف على الأقل)',
        'confirm' => 'تأكيد كلمة المرور الجديدة',
        'submit' => 'تغيير كلمة المرور',
        'sessions_note' => 'بعد التغيير تنتهي جلساتك على الأجهزة الأخرى.',
        'changed' => 'تم تغيير كلمة المرور، وأُنهيت جلساتك على الأجهزة الأخرى.',
        'current_required' => 'يجب إدخال كلمة المرور الحالية.',
        'current_wrong' => 'كلمة المرور الحالية غير صحيحة.',
        'same_as_current' => 'يجب أن تختلف كلمة المرور الجديدة عن الحالية.',
        'required' => 'يجب إدخال كلمة المرور.',
        'min' => 'يجب ألا تقل كلمة المرور عن :min أحرف.',
        'max' => 'كلمة المرور طويلة جداً.',
        'confirmed' => 'تأكيد كلمة المرور غير مطابق.',
    ],
];
