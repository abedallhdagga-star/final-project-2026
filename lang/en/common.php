<?php

// Shared interface text (navigation, buttons, pagination, language names).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Top bar: navigation links and the sign-out button.
    'nav' => [
        'dashboard' => 'Dashboard',
        'members_search' => 'Member search',
        'reports' => 'Financial reports',
        'staff' => 'Staff',
        'discounts' => 'Discounts',
        'my_cash_closing' => 'My cash closing',
        'subscription_alerts' => 'Subscription alerts',
        'cash_closings_log' => 'Cash closings log',
        'password' => 'Password',
        'logout' => 'Sign out',
    ],

    // The signed-in account's role badge in the top bar.
    'roles' => [
        'admin' => 'Admin',
        'cashier' => 'Cashier',
    ],

    // A missing actor, method or time on an old record.
    'not_recorded' => 'Not recorded',

    // Row action buttons shared by the dashboard tables.
    'actions' => [
        'actions' => 'Actions',
        'edit' => 'Edit',
        'save' => 'Save changes',
        'activate' => 'Activate',
        'deactivate' => 'Deactivate',
        'delete' => 'Delete',
    ],

    // partials/pagination.
    'pagination' => [
        'label' => 'Pagination',
        'previous' => 'Previous',
        'next' => 'Next',
        'summary' => 'Page :current of :last (:total records)',
    ],

    // Each language's own name, for the language switch (phase E-3).
    'languages' => [
        'ar' => 'العربية',
        'en' => 'English',
    ],

    // LocaleController: a language outside Locale::supported().
    'locale_unsupported' => 'The selected language is not supported.',
];
