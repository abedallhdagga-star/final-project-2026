<?php

// Daily cash closing (cash-closing/*, CashClosingController,
// CashClosingService). Role names are common.roles.*.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Closing statuses (submitted → approved).
    'status' => [
        'submitted' => 'Awaiting approval',
        'approved' => 'Approved',
    ],

    // Drawer methods; "unspecified" is an operation with no method.
    'methods' => [
        'cash' => 'Cash',
        'card' => 'Card',
        'transfer' => 'Bank transfer',
        'unspecified' => 'Unspecified method',
    ],

    'none' => 'None',
    'details' => 'Details',
    'empty' => 'No closings yet.',

    // partials/close-form (blind count). ":date" in the confirm text is
    // filled in the browser with the chosen day.
    'form' => [
        'confirm' => 'Close the cash drawer for :date? The closing cannot be edited or undone afterwards.',
        'business_date' => 'Business day',
        'counted_cash' => 'Cash counted in the drawer',
        'notes' => 'Note (optional)',
    ],

    // cash-closing/own (the signed-in staff member's drawer).
    'own' => [
        'title' => 'Cash closing',
        'not_configured' => 'The cash closing start date has not been set yet, so closing is not possible now. Contact an admin.',
        'open_operations' => 'Your drawer\'s open operations',
        'counts_only' => 'Counts only: the expected amount is shown after you enter what you counted and close the drawer.',
        'method' => 'Method',
        'payments_received' => 'Payments received',
        'refunds_from_drawer' => 'Refunds from your drawer',
        'last_closed' => 'Last closed day: :date',
        'start_date' => 'System start: :date',
        'close_title' => 'Close the drawer',
        'close_help' => 'Count the cash in the drawer and enter the amount. Days are closed in order, oldest first.',
        'close_button' => 'Close the drawer',
        'history' => 'My earlier closings',
    ],

    // cash-closing/index (admins: every drawer and closing).
    'index' => [
        'title' => 'Cash closings',
        'not_configured' => 'The cash closing start date (CASH_CLOSING_START_DATE) has not been set, so nobody can close until it is.',
        'start_date' => 'System start: :date. Operations before this date are not part of any closing.',
        'drawers' => 'Staff drawers',
        'staff' => 'Staff member',
        'status' => 'Status',
        'active' => 'Active',
        'inactive' => 'Inactive',
        'open_count' => 'Open operations',
        'last_closed' => 'Last closed day',
        'close_for' => 'Close on their behalf',
        'close' => 'Close the drawer',
        'close_button_for' => 'Close the drawer of :name',
        'closings' => 'Closings',
        'owner' => 'Drawer owner',
        'closed_by' => 'Closed by',
        'difference_adjusted' => 'Difference after adjustments',
    ],

    // Columns shared by the closings tables.
    'columns' => [
        'business_date' => 'Business day',
        'expected' => 'Expected cash',
        'counted' => 'Counted',
        'difference' => 'Difference',
        'status' => 'Status',
    ],

    // cash-closing/show (one closing).
    'show' => [
        'title' => 'Cash closing :date',
        'heading' => 'Cash closing for :date',
        'owner' => 'Drawer owner:',
        'closed_by' => 'Closed by:',
        'closed_at' => 'on :date (:zone time)',
        'status' => 'Status: :status',
        'approved_by' => 'Approved by:',
        'approved_at' => 'on :date',
        'notes' => 'Note:',
        'expected' => 'Expected cash in the drawer',
        'expected_hint' => 'Cash payments minus cash refunds',
        'counted' => 'Counted cash',
        'difference' => 'Difference (shortage or surplus)',
        'difference_adjusted' => 'Difference after adjustments',
        'by_method' => 'Totals by method',
        'method' => 'Method',
        'received' => 'Received',
        'refunded' => 'Refunded from the drawer',
        'net' => 'Net',
        'operations' => 'Operations (payments: :payments, refunds: :refunds)',
        'operations_late' => 'Operations (payments: :payments, refunds: :refunds, of which :late are late from earlier days)',
        'type' => 'Type',
        'member' => 'Member',
        'amount' => 'Amount',
        'time' => 'Time (:zone)',
        'notes_column' => 'Notes',
        'payment' => 'Payment #:id',
        'refund' => 'Refund #:id',
        'late' => 'Late from an earlier day',
        'refunded_by' => 'Done by:',
        'no_items' => 'No operations in this closing.',
        'adjustments' => 'Adjustments',
        'reason' => 'Reason',
        'added_by' => 'Added by',
        'no_adjustments' => 'No adjustments.',
        'approve_title' => 'Approve the closing',
        'self_approval_blocked' => 'This is your own drawer\'s closing and there is another active admin, so another admin must approve it.',
        'approve_confirm' => 'Approve this closing? An approval cannot be undone.',
        'approve' => 'Approve the closing',
        'adjustment_title' => 'Add an adjustment',
        'adjustment_help' => 'The amount (positive or negative) is added to the closing difference; the closing itself does not change.',
        'adjustment_confirm' => 'Add this adjustment? It cannot be edited or deleted once added.',
        'adjustment_amount' => 'Amount',
        'adjustment_reason' => 'Reason',
        'adjustment_submit' => 'Add adjustment',
    ],

    // Success flashes (CashClosingController).
    'flash' => [
        'closed' => 'Cash drawer closed. This closing cannot be edited.',
        'approved' => 'Closing approved. It can no longer be changed.',
        'adjustment_added' => 'Adjustment added. The original closing stayed as it was.',
    ],

    // Business rule refusals (CashClosingService).
    'errors' => [
        'not_allowed_for_other' => 'You are not allowed to close another staff member\'s drawer.',
        'not_configured' => 'The cash closing start date (CASH_CLOSING_START_DATE) has not been set yet. Contact an admin.',
        'invalid_date' => 'The business day is invalid.',
        'before_start' => 'A day before the cash closing start date (:date) cannot be closed.',
        'future_day' => 'A day that has not come yet cannot be closed.',
        'negative_count' => 'The counted amount cannot be negative.',
        'already_processed' => 'This request has already been processed.',
        'already_closed' => 'This day\'s drawer is already closed and cannot be closed again.',
        'older_than_last' => 'A day older than the last closed day of this drawer (:date) cannot be closed.',
        'close_earlier_first' => 'Close :date first; it has operations that are not closed yet.',
        'changed_during_close' => 'The drawer\'s operations changed during the closing, and nothing was saved. Try again.',
        'self_approval' => 'You cannot approve your own drawer\'s closing while there is another active admin. Another admin must approve it.',
        'approve_admin_only' => 'Only an admin can approve a closing.',
        'approve_no_permission' => 'You are no longer allowed to approve closings.',
        'already_approved' => 'This closing is already approved.',
        'adjustment_admin_only' => 'Only an admin can add an adjustment.',
        'adjustment_zero' => 'The adjustment amount must not be zero.',
        'adjustment_reason' => 'Enter the adjustment reason.',
        'adjustment_no_permission' => 'You are no longer allowed to add adjustments.',
        'closer_inactive' => 'You are no longer allowed to close the drawer because your account is inactive.',
        'closer_no_permission' => 'You are no longer allowed to close the drawer.',
        'closer_not_for_other' => 'You are no longer allowed to close another staff member\'s drawer.',
    ],

    // Form validation (CashClosingController).
    'validation' => [
        'adjustment_amount_required' => 'Enter the adjustment amount.',
        'adjustment_amount_numeric' => 'The adjustment amount must be a number.',
        'adjustment_amount_decimal' => 'The adjustment amount must have at most two decimal places.',
        'adjustment_amount_not_zero' => 'The adjustment amount must not be zero.',
        'adjustment_amount_too_large' => 'The adjustment amount is too large.',
        'adjustment_reason_required' => 'Enter the adjustment reason.',
        'adjustment_reason_string' => 'The adjustment reason is invalid.',
        'adjustment_reason_max' => 'The adjustment reason must not be longer than 500 characters.',
        'business_date_required' => 'Choose the business day.',
        'business_date_format' => 'The business day is invalid.',
        'counted_required' => 'Enter the cash counted in the drawer.',
        'counted_numeric' => 'The counted amount must be a number.',
        'counted_decimal' => 'The counted amount must have at most two decimal places.',
        'counted_min' => 'The counted amount cannot be negative.',
        'counted_max' => 'The counted amount is too large.',
        'notes_string' => 'The note is invalid.',
        'notes_max' => 'The note must not be longer than 500 characters.',
        'invalid_request' => 'The request is invalid.',
    ],
];
