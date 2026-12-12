<?php

// Invoices and payments: pay, cancel invoice and refunds.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Payment::statusLabel(). "refunded" is a legacy value (refunds live
    // in the refunds table) and is shown as such.
    'status' => [
        'unpaid' => 'Unpaid',
        'paid' => 'Paid',
        'refunded' => 'Refunded (legacy status)',
        'cancelled' => 'Cancelled',
    ],

    // Payment::methodLabel(); "none" when an invoice has no method.
    'methods' => [
        'cash' => 'Cash',
        'card' => 'Card',
        'transfer' => 'Bank transfer',
        'none' => 'No payment method',
    ],

    // The dashboard's payments table and row actions.
    'table' => [
        'title' => 'Payments and dues',
        'member' => 'Member',
        'amount' => 'Amount',
        'status' => 'Status',
        'description' => 'Description',
        'record' => 'Record payment',
        'refunded' => 'Refunded:',
        'cancelled' => 'Cancelled on :date by',
        'reason' => 'Reason:',
        'refund' => 'Refund of :amount on :date by',
        'refund_from' => 'From the drawer of:',
        'refund_method' => '· Method: :method',
        'refund_legacy' => 'Drawer and method: not recorded (old refund)',
        'refund_receipt' => 'Print refund receipt',
        'issued_by' => 'Issued by:',
        'paid_by' => 'Payment recorded by:',
        'paid_at' => 'on :date',
        'payment_receipt' => 'Print payment receipt',
        'pay' => 'Confirm payment and renewal',
        'unpaid' => 'Unpaid',
        'frozen_note' => "Subscription frozen: this invoice can't be paid until it is unfrozen.",
        'cancel' => 'Cancel invoice',
        'cancel_confirm' => 'Cancel this unpaid invoice? It will not be deleted, and it will no longer count as a due for the member.',
        'cancel_confirm_pending' => 'Cancel this unpaid invoice? It will not be deleted, and it will no longer count as a due for the member. Its pending subscription will be cancelled with it.',
        'cancel_reason' => 'Cancellation reason',
        'cancel_submit' => 'Confirm invoice cancellation',
        'paid' => 'Paid (:date)',
        'cancelled_short' => 'Cancelled',
        'empty' => 'No financial records.',
    ],

    // The dashboard's refund form.
    'refund_form' => [
        'title' => 'Refund',
        'confirm' => 'Record this refund? It cannot be deleted or edited once recorded, and the subscription will not be cancelled automatically.',
        'amount' => 'Amount (maximum :max)',
        'source' => 'From the drawer of (the staff member whose drawer the money left)',
        'method' => 'Refund method',
        'reason' => 'Refund reason',
        'submit' => 'Confirm refund',
    ],

    // Success flashes (PaymentController, RefundController).
    'flash' => [
        'paid' => 'Payment recorded; the subscription status was updated automatically.',
        'invoice_cancelled' => 'Invoice cancelled. No record was deleted.',
        'refunded' => 'Refund recorded. The original payment did not change.',
    ],

    // Business rule refusals (SubscriptionService, CancellationService,
    // RefundService).
    'errors' => [
        'already_paid' => 'This invoice is already paid.',
        'cancelled_cannot_pay' => 'This invoice is cancelled and cannot be paid.',
        'cannot_pay' => 'This invoice cannot be paid.',
        'subscription_frozen' => "This invoice can't be paid while its subscription is frozen. Unfreeze the subscription first, then record the payment.",
        'cancel_paid' => 'A paid invoice cannot be cancelled.',
        'already_cancelled' => 'This invoice is already cancelled.',
        'cannot_cancel' => 'This invoice cannot be cancelled.',
        'already_processed' => 'This request has already been processed.',
        'refund_invalid_method' => 'The refund method is invalid.',
        'refund_unpaid' => 'An unpaid invoice cannot be refunded.',
        'refund_amount_positive' => 'The refund amount must be greater than zero.',
        'refund_exceeds' => 'The refund amount is more than what is left to refund on this payment (:remaining).',
        'refund_no_permission' => 'You are no longer allowed to refund payments.',
        'refund_source_invalid' => 'The staff member chosen as the source of the money does not exist or their account is inactive.',
    ],

    // Form validation (RefundController, CancellationReason).
    'validation' => [
        'refund_amount_required' => 'Enter the refund amount.',
        'refund_amount_numeric' => 'The refund amount must be a number.',
        'refund_amount_decimal' => 'The refund amount must have at most two decimal places.',
        'refund_amount_gt' => 'The refund amount must be greater than zero.',
        'refund_amount_max' => 'The refund amount is too large.',
        'refund_reason_required' => 'Enter the refund reason.',
        'refund_reason_string' => 'The refund reason is invalid.',
        'refund_reason_max' => 'The refund reason must not be longer than 500 characters.',
        'refund_source_required' => 'Choose the staff member whose drawer the money left.',
        'refund_source_integer' => 'The selected staff member is invalid.',
        'refund_source_exists' => 'The staff member chosen as the source of the money does not exist or their account is inactive.',
        'refund_method_required' => 'Choose the refund method.',
        'refund_method_in' => 'The refund method is invalid.',
        'invalid_request' => 'The request is invalid.',
        'cancel_reason_required' => 'Enter the cancellation reason.',
        'cancel_reason_string' => 'The cancellation reason is invalid.',
        'cancel_reason_max' => 'The cancellation reason must not be longer than 500 characters.',
    ],
];
