<?php

// Staff accounts (staff page, StaffController, StaffService). Role names
// are common.roles.*.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'Staff',
    'note' => [
        'never_deleted' => 'No account is ever deleted; it is deactivated instead, and its name stays on the operations it performed.',
        'sessions' => 'Deactivating an account or setting a new password for it ends all its sessions at once. A staff member given an account or a password must change it at the next sign-in.',
    ],
    'form' => [
        'add_title' => 'Add a staff member',
        'name' => 'Name',
        'email' => 'Email',
        'role' => 'Role',
        'temporary_password' => 'Temporary password (at least :min characters)',
        'confirm_password' => 'Confirm password',
        'create' => 'Create account',
        'save' => 'Save',
        'new_password_title' => 'New password',
        'new_password' => 'New password',
        'set_password' => 'Set',
        'set_password_confirm' => 'All sessions of this account will be ended. Continue?',
        'deactivate_confirm' => 'Deactivate this account and end its sessions?',
        'reactivate' => 'Reactivate',
    ],
    'table' => [
        'name' => 'Name',
        'email' => 'Email',
        'role' => 'Role',
        'status' => 'Status',
        'actions' => 'Actions',
        'you' => 'You',
        'active' => 'Active',
        'must_change' => 'Must change the password at the next sign-in',
        'inactive' => 'Inactive',
        'since' => 'Since :date',
        'by' => 'by',
    ],

    // Success flashes (StaffController).
    'flash' => [
        'created' => 'Account created. The staff member will be asked to change the password at the first sign-in.',
        'updated' => 'Staff details saved.',
        'reactivated' => 'Account reactivated.',
        'deactivated' => 'Account deactivated and its sessions ended.',
        'password_reset' => 'New password set and the account\'s sessions ended. The staff member will be asked to change it at the next sign-in.',
    ],

    // Business rule refusals (StaffService).
    'errors' => [
        'email_taken' => 'This email is used by another account.',
        'self_demote' => 'You cannot lower your own role.',
        'last_admin_demote' => 'The last active admin cannot be changed to cashier.',
        'already_active' => 'This account is already active.',
        'already_inactive' => 'This account is already inactive.',
        'self_deactivate' => 'You cannot deactivate your own account.',
        'last_admin_deactivate' => 'The last active admin cannot be deactivated.',
        'no_permission' => 'You are no longer allowed to manage staff.',
        'missing' => 'This account no longer exists.',
        'invalid_role' => 'The role is invalid.',
    ],

    // Form validation (StaffController::messages()).
    'validation' => [
        'name_required' => 'Enter the staff member\'s name.',
        'name_max' => 'The name is too long.',
        'email_required' => 'Enter the email.',
        'email_email' => 'The email is invalid.',
        'email_max' => 'The email is too long.',
        'email_unique' => 'This email is used by another account.',
        'role_required' => 'Choose the role.',
        'role_in' => 'The role is invalid.',
        'invalid_request' => 'The request is invalid.',
    ],
];
