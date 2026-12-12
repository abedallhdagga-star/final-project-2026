<?php

// Financial reports page and CSV export.
// The same keys must exist in lang/ar and lang/en (tests check it).
// Only labels are translated: amounts, counts, dates (Y-m-d) and plan
// names stay as they are, in both languages.
return [
    'title' => 'Financial reports',

    // ReportController::typeLabel() / typeLabels().
    'types' => [
        'day' => 'Daily',
        'month' => 'Monthly',
        'year' => 'Yearly',
    ],

    // The first column of the period table.
    'period_units' => [
        'day' => 'Day',
        'month' => 'Month',
        'year' => 'Year',
    ],

    'filters' => [
        'type' => 'Report type',
        'from' => 'From date',
        'to' => 'To date',
        'show' => 'Show report',
        'download_csv' => 'Download CSV',
        'limits' => 'Maximum: one year for the daily report and ten years for the monthly and yearly reports. Days and months are counted in :zone time (:timezone), including daylight saving time.',
    ],

    'note' => [
        'revenue' => 'Revenue is counted by payment date. Refunds are deducted in the period of the refund date and attributed to the original payment\'s plan and payment method. Cancelled invoices are counted neither as revenue nor as unpaid.',
        'plan_names' => 'Plan names shown are their current names; renaming a plan may change the name shown in earlier reports, but it does not change the amounts.',
        // ReportController::discountNote(): on the page and in the CSV.
        'discounts' => 'List prices and discounts come from the discount copy saved with each invoice when it was issued, and are counted by the invoice\'s payment date. For invoices without a discount, including older invoices, the list price equals their amount. Paid is the amount after the discount, and a refund does not reverse the discount.',
    ],

    'anomalies' => [
        'title' => 'Records excluded from the totals (:count)',
        'explain' => 'They are not counted in any figure on this page and have not been changed.',
        // ReportController::anomalyLabels().
        'legacy_refunded' => 'Old payments with the "refunded" status (no longer used)',
        'paid_without_date' => 'Paid payments without a payment date',
        'refunds_of_excluded' => 'Refunds of excluded payments',
    ],

    'discount_alert' => [
        'title' => 'Discount warning',
        // ReportController::discountMismatchLabel(): on the page and in the CSV.
        'mismatch' => 'Paid payments whose discount copy does not match the invoice (their amount is counted in Paid; their discount is not counted)',
    ],

    'stats' => [
        'summary' => 'Period summary',
        'list_total' => 'Total list price',
        'list_hint' => '{1} Before discounts, for :count payment|[0,*] Before discounts, for :count payments',
        'discount_total' => 'Total discounts',
        'discount_hint' => '{1} On :count discounted payment|[0,*] On :count discounted payments',
        'paid_total' => 'Total paid (after discount)',
        'paid_hint' => '{1} :count payment|[0,*] :count payments',
        'refund_total' => 'Total refunds',
        'refund_hint' => '{1} :count refund|[0,*] :count refunds',
        'net' => 'Net revenue',
        'net_hint' => 'Paid minus refunds',
        'unpaid_now' => 'Unpaid now',
        'unpaid_now_hint' => '{1} :count invoice due now (all periods)|[0,*] :count invoices due now (all periods)',
        'unpaid_issued' => 'Issued in the period and unpaid',
        'invoices_hint' => '{1} :count invoice|[0,*] :count invoices',
        'cancelled' => 'Cancelled invoices',
        'cancelled_hint' => '{1} :count invoice by cancellation date|[0,*] :count invoices by cancellation date',
    ],

    'table' => [
        // :type is a types.* label.
        'heading' => ':type report from :from to :to',
        'payments' => 'Payments',
        'list' => 'List price',
        'discounts' => 'Discounts',
        'paid' => 'Paid (after discount)',
        'refunds_count' => 'Refunds',
        'refunds' => 'Refunded',
        'net' => 'Net',
        'cancelled_count' => 'Cancelled',
        'cancelled_amount' => 'Cancelled amount',
        'total' => 'Total',
        'partial_period' => [
            'month' => 'If the range starts or ends mid-month, the first and last months include only the days inside the range.',
            'year' => 'If the range starts or ends mid-year, the first and last years include only the days inside the range.',
        ],
        'by_plan' => 'By plan',
        'by_method' => 'By payment method',
        'plan' => 'Plan',
        'method' => 'Payment method',
        'no_plan' => 'No plan',
        // A plan whose row is gone (shown with its id).
        'plan_number' => 'Plan #:id',
        'empty' => 'No payments or refunds in this period.',
    ],

    // ReportController::csvRows(). Dates stay Y-m-d and money cells numeric.
    'csv' => [
        'title' => 'Financial report',
        'from' => 'From',
        'to' => 'To',
        'timezone' => 'Time zone',
        'note' => 'Note',
        'plan_names' => 'Plan names are their current names; renaming a plan may change the name shown in earlier reports without changing the amounts.',
        'period' => 'Period',
        'paid_count' => 'Paid payments',
        'discounted_count' => 'Discounted payments',
        'list' => 'List price',
        'discounts' => 'Discounts',
        'paid' => 'Paid (after discount)',
        'refund_count' => 'Refunds',
        'refunds' => 'Refunded',
        'net' => 'Net',
        'cancelled_count' => 'Cancelled invoices',
        'cancelled_amount' => 'Cancelled invoices amount',
        'total' => 'Total',
        'unpaid' => 'Unpaid',
        'invoice_count' => 'Invoices',
        'amount' => 'Amount',
        'unpaid_now' => 'Due now',
        'unpaid_issued' => 'Issued in the period and still unpaid',
        'plan' => 'Plan',
        'method' => 'Payment method',
        'excluded' => 'Records excluded from the totals',
        'count' => 'Count',
        'discount_alerts' => 'Discount warnings',
    ],

    'validation' => [
        'type_in' => 'The report type is invalid.',
        'from_format' => 'The start date is invalid; use the format year-month-day.',
        'to_format' => 'The end date is invalid; use the format year-month-day.',
        'from_min' => 'The start date must be in 2000 or later.',
        'to_max' => 'The end date must be in 2100 or earlier.',
        'to_before_from' => 'The end date must not be before the start date.',
        'daily_too_long' => 'A daily report cannot be longer than one year. Choose a shorter range or use the monthly report.',
        'long_too_long' => 'A monthly or yearly report cannot be longer than ten years. Choose a shorter range.',
    ],
];
