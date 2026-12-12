<?php

// Sign-in, sign-out and forced password change pages.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // auth/login and Auth\LoginController (also the deactivated-account sign-out).
    'login' => [
        'title' => 'Sign in - Subscription management',
        'heading' => 'Staff sign-in',
        'email' => 'Email',
        'password' => 'Password',
        'remember' => 'Remember me',
        'submit' => 'Sign in',
        'throttled' => 'Too many sign-in attempts. Try again in :seconds seconds.',
        'failed' => 'The email or password is incorrect.',
        'deactivated' => 'This account has been deactivated. Contact the administrator.',
    ],

    // account/password, AccountPasswordController and the password messages shared with the staff forms.
    'password' => [
        'title' => 'Change password',
        'must_change' => 'An administrator set your password. You must choose a new password before you continue.',
        'current' => 'Current password',
        'new' => 'New password (at least :min characters)',
        'confirm' => 'Confirm the new password',
        'submit' => 'Change password',
        'sessions_note' => 'After the change, your sessions on other devices end.',
        'changed' => 'Your password was changed, and your sessions on other devices were ended.',
        'current_required' => 'Enter your current password.',
        'current_wrong' => 'The current password is incorrect.',
        'same_as_current' => 'The new password must be different from the current one.',
        'required' => 'Enter a password.',
        'min' => 'The password must be at least :min characters.',
        'max' => 'The password is too long.',
        'confirmed' => 'The password confirmation does not match.',
    ],
];
