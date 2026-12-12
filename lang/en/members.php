<?php

// Members: add/edit/status, search and the member details page.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Member::statusLabel().
    'status' => [
        'active' => 'Active',
        'inactive' => 'Inactive',
    ],

    'deleted_badge' => 'Deleted',
    'not_recorded' => 'Not recorded',

    // The dashboard's add form and members table.
    'form' => [
        'add_title' => 'Add a new member',
        'name' => 'Member name',
        'phone' => 'Mobile number',
        'email' => 'Email (optional)',
        'add' => 'Add',
    ],
    'table' => [
        'title' => 'Members and dues',
        'search_link' => 'Search for a member by name, mobile or membership number, and see their full details',
        'name' => 'Name',
        'phone' => 'Mobile',
        'status' => 'Status',
        'unpaid' => 'Unpaid dues',
        'unpaid_blocks' => ':amount (unpaid dues block renewal)',
        'no_dues' => 'No dues',
        'empty' => 'No members yet.',
    ],
    'confirm' => [
        'deactivate' => 'Deactivate this member? No subscriptions or renewals can be created for them until they are reactivated.',
        'delete' => 'Delete this member? They will be hidden from the lists and their financial records kept. A member with an active or frozen subscription or unpaid dues cannot be deleted.',
    ],

    // Success flashes (MemberController).
    'flash' => [
        'created' => 'Member added.',
        'updated' => 'Member details updated.',
        'activated' => 'Member activated.',
        'deactivated' => 'Member deactivated. No subscriptions or renewals can be created for them until they are reactivated.',
        'deleted' => 'Member deleted.',
    ],

    // Business rule refusals (MemberService, SubscriptionService).
    'errors' => [
        'invalid_status' => 'The member status is invalid.',
        'already_active' => 'This member is already active.',
        'already_inactive' => 'This member is already inactive.',
        'delete_has_subscription' => 'A member with an active, frozen or pending payment subscription cannot be deleted. You can deactivate them instead.',
        'delete_has_dues' => 'A member with unpaid dues cannot be deleted. Unpaid amount: :amount',
        'deleted' => 'This member has been deleted.',
        'inactive' => 'This member is inactive. Activate them before creating or renewing a subscription.',
    ],

    // members/index (search).
    'search' => [
        'title' => 'Member search',
        'query' => 'Name, mobile or membership number',
        'placeholder' => 'e.g. Ahmad, 0599, #000123',
        'status' => 'Status',
        'filters' => [
            'all' => 'All',
            'active' => 'Active',
            'inactive' => 'Inactive',
            'dues' => 'Has dues',
        ],
        'show_deleted' => 'Show deleted',
        'submit' => 'Search',
        'clear' => 'Clear search',
        'help_name' => 'Arabic name search ignores the differences between (أ إ آ ا), (ة ه), (ى ي), (ؤ و), (ئ ي) and diacritics. A number search (3 digits or more) looks in the mobile and the membership number;',
        'help_number' => 'type #123 or M-123 to search by membership number only.',
        'columns' => [
            'number' => 'Membership no.',
            'name' => 'Name',
            'phone' => 'Mobile',
            'status' => 'Status',
            'unpaid' => 'Unpaid dues',
            'latest' => 'Latest subscription',
        ],
        'details' => 'Details',
        'no_subscription' => 'No subscription',
        'no_results' => 'No results match “:q”.',
        'no_filter_results' => 'No members match this filter.',
        // Search input refusals (MemberController, MemberSearch).
        'too_long' => 'The search text is too long. The maximum is :max characters.',
        'invalid_text' => 'The search text is invalid.',
        'invalid_status' => 'The status filter is invalid.',
        'invalid_deleted' => 'The show deleted option is invalid.',
        'phone_too_short' => 'Enter at least :digits digits to search by mobile, or type the membership number as #123.',
        'name_too_short' => 'Enter at least 2 letters to search by name.',
    ],

    // members/show (details).
    'show' => [
        'title' => 'Member details',
        'back' => 'Back to member search',
        'deleted_notice' => 'This member was deleted on :date. The page is read only, and their financial records are kept as they are.',
        'number' => 'Membership no.',
        'phone' => 'Mobile',
        'email' => 'Email',
        'no_email' => 'None',
        'status' => 'Status',
        'deleted_at' => 'Deleted on',
        'created_at' => 'Added on',
        'summary' => 'Member summary',
        'current' => 'Current subscription',
        'current_period' => 'from :from to :to',
        'remaining' => '{1} Remaining: :days day|[0,*] Remaining: :days days',
        'none' => 'None',
        'no_current' => 'No active, frozen or pending payment subscription.',
        'unpaid' => 'Unpaid dues',
        'unpaid_count' => 'Unpaid invoices: :count',
        'unpaid_blocks' => 'They block a new subscription or renewal until they are paid or cancelled.',
        'paid' => 'Total paid',
        'paid_count' => 'Paid invoices: :count',
        'refunded' => 'Total refunded',
        'refunded_hint' => 'From this member\'s paid invoices',
        'subscriptions' => 'Subscriptions',
        'subscription_columns' => [
            'plan' => 'Plan',
            'status' => 'Status',
            'starts_at' => 'Start date',
            'ends_at' => 'End date',
            'frozen_days' => 'Freeze days',
            'created_by' => 'Created by',
            'cancellation' => 'Cancellation',
        ],
        'frozen_days' => ':used of :max',
        'not_set' => 'Not set',
        'cancelled_on' => 'On :date by :actor',
        'reason' => 'Reason:',
        'no_subscriptions' => 'This member has no subscriptions.',
        'invoices' => 'Invoices, payments and refunds',
        'invoice_columns' => [
            'invoice' => 'Invoice',
            'amount' => 'Amount',
            'duration' => 'Duration',
            'status' => 'Status',
            'method' => 'Payment method',
            'issued' => 'Issued',
            'paid' => 'Payment',
            'cancellation_refunds' => 'Cancellation and refunds',
        ],
        'days' => '{1} :days day|[0,*] :days days',
        'issued_by' => 'Issued by: :actor',
        'paid_by' => 'Payment recorded by: :actor',
        'invoice_cancelled' => 'Cancelled on :date by :actor',
        'refund' => 'Refund of :amount on :date by :actor',
        'refund_from' => 'From the drawer of: :actor',
        'refund_method' => '· Method: :method',
        'no_invoices' => 'This member has no invoices.',
        'timeline' => 'Activity log (newest first)',
        'timeline_note_recorded' => 'Shows only the operations that are actually recorded: subscription created, invoice issued, payment, invoice cancelled, subscription cancelled and refund.',
        'timeline_note_missing' => 'Deactivation, activation, edits and freezes have no history, so they do not appear here. “Not recorded” means the person who did it was not saved at the time.',
        'timeline_columns' => [
            'time' => 'Time',
            'event' => 'Operation',
            'details' => 'Details',
            'actor' => 'By',
        ],
        'timeline_invoice' => 'Invoice #:id',
        'timeline_from' => '· From the drawer of: :actor',
        'no_events' => 'No operations are recorded for this member.',
    ],

    // MemberProfileService::eventLabel().
    'events' => [
        'subscription_created' => 'Subscription created',
        'invoice_issued' => 'Invoice issued',
        'invoice_paid' => 'Invoice paid',
        'invoice_cancelled' => 'Invoice cancelled',
        'subscription_cancelled' => 'Subscription cancelled',
        'refund' => 'Refund',
    ],
];
