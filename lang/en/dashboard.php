<?php

// The dashboard page: title and summary cards. The forms and tables use
// the members, plans, subscriptions and payments files.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'Subscription management',
    'heading' => 'Subscription management',
    'summary' => 'Summary',
    'stats' => [
        'members' => 'Members',
        'active' => 'Active subscriptions',
        'active_hint' => 'Out of :total subscriptions (frozen: :frozen, pending payment: :pending)',
        'ending_soon' => 'Subscriptions ending within :days days',
        'alerts' => 'Subscription alerts',
        'unpaid' => 'Unpaid dues',
        'unpaid_hint' => 'Invoices: :count',
        'paid' => 'Total paid before refunds',
        'paid_hint' => 'Payments: :count',
        'net' => 'Net revenue',
        'net_hint' => 'Paid minus refunds (:refunded)',
        'reports' => 'Financial reports',
    ],
];
