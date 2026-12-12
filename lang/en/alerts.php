<?php

// Subscription alerts (subscription-alerts/index, SubscriptionAlertController).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'Subscription alerts',
    'note_days' => 'Days are counted in :zone time (:timezone), and today is :today.',
    'note_access' => 'A member keeps access for the whole last day of their subscription. This page is read only; renewals are done from the dashboard.',
    'ending_title' => 'Subscriptions ending within :days days',
    'period' => 'Period',
    'days_option' => ':days days',
    'show' => 'Show',
    'ending_label' => 'Subscriptions ending soon',
    'columns' => [
        'number' => 'Membership no.',
        'member' => 'Member',
        'phone' => 'Mobile',
        'plan' => 'Plan',
        'ends_at' => 'End date',
        'remaining' => 'Remaining',
        'since' => 'Since',
        'notes' => 'Notes',
    ],
    'ends_today' => 'Ends today',
    'days_left' => ':days days',
    'days_since' => '{1} :days day|[0,*] :days days',
    'badges' => [
        'inactive' => 'Inactive',
        'later' => 'Has a later subscription',
        'pending' => 'Has a subscription pending payment',
        'unpaid_renewal' => 'Renewal pending payment',
        'awaiting_expiry' => 'Awaiting automatic update',
    ],
    'member_details' => 'Member details',
    'ending_empty' => 'No subscriptions end within :days days.',
    'ended_title' => 'Subscriptions that ended in the last :days days without renewal',
    'ended_note' => 'Shows the latest ended subscription of each member who has no current or frozen subscription. An unpaid renewal invoice or a subscription pending payment does not count as a renewal.',
    'ended_label' => 'Subscriptions that ended without renewal',
    'ended_empty' => 'No subscriptions ended in the last :days days without renewal.',

    // Filter validation (SubscriptionAlertController).
    'validation' => [
        'days_in' => 'The alert period is invalid. The options are 3, 7 or 14 days.',
        'page' => 'The page number is invalid.',
    ],
];
