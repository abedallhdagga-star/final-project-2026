<?php

// The discount catalogue (discounts/index, DiscountController,
// DiscountService, Discount).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'title' => 'Discounts',

    // Discount::typeLabel() / typeLabels().
    'types' => [
        'percent' => 'Percentage',
        'fixed' => 'Fixed amount',
    ],

    // Discount::availabilityLabel(), on a local business date.
    'availability' => [
        'available' => 'Available today',
        'upcoming' => 'Not started',
        'expired' => 'Ended',
        'inactive' => 'Disabled',
    ],

    'note' => [
        'catalogue' => 'This is the list of approved discounts. Staff choose an available discount when creating a subscription or requesting a renewal, and each invoice keeps a fixed copy of it.',
        'used' => 'A discount used on invoices cannot change its type, value or plan and cannot be deleted; its name, dates and notes can be edited and it can be disabled.',
        'receipt_warning' => 'Note: the discount name is printed on the customer\'s receipt as it was when the invoice was issued, so choose a name suitable for customers.',
        'receipt_notes' => 'Notes do not appear on the receipt.',
        'limits' => 'A percentage is below 100% with at most two decimal places, and a fixed amount for a specific plan must be below its price.',
        'dates' => 'Dates are in Palestine time and include the start and end days. To stop a discount, disable it.',
    ],

    'form' => [
        'add_title' => 'Add a discount',
        'name' => 'Discount name',
        'type' => 'Type',
        'percent_new' => 'Percentage % (for a percentage discount)',
        'percent' => 'Percentage %',
        'fixed_new' => 'Amount :currency (for a fixed amount discount)',
        'fixed' => 'Amount :currency',
        'plan' => 'Plan',
        'all_plans' => 'All plans',
        'plan_option' => ':name - :price',
        'plan_option_inactive' => ':name - :price (inactive)',
        'from_optional' => 'From date (optional)',
        'until_optional' => 'Until date (optional)',
        'notes_optional' => 'Notes (optional)',
        'from' => 'From date',
        'until' => 'Until date',
        'notes' => 'Notes',
        'add' => 'Add discount',
        'save' => 'Save',
        'used_locked' => 'This discount is used on invoices: its type, value and plan cannot be changed.',
    ],

    'table' => [
        'number' => 'No.',
        'name' => 'Name',
        'type' => 'Type',
        'value' => 'Value',
        'plan' => 'Plan',
        'validity' => 'Validity',
        'status_today' => 'Status today',
        'log' => 'History',
        'actions' => 'Actions',
        'used' => 'Used',
        'plan_inactive' => 'Inactive',
        'all_plans' => 'All plans',
        'from' => 'From :date',
        'until' => 'Until :date',
        'open' => 'open',
        'created' => 'Created by :actor on :date',
        'updated' => 'Last edited by: :actor on :date',
        'delete_confirm' => 'Delete this discount permanently?',
        'empty' => 'No discounts yet.',
    ],

    // Success flashes (DiscountController).
    'flash' => [
        'created' => 'Discount added. It is offered when issuing invoices while it is active and within its dates.',
        'updated' => 'Discount updated.',
        'activated' => 'Discount enabled.',
        'deactivated' => 'Discount disabled.',
        'deleted' => 'Discount deleted.',
    ],

    // Business rule refusals (DiscountService).
    'errors' => [
        'used_value_locked' => 'The type, value or plan of a discount cannot be changed once it is used on invoices. Create a new discount instead.',
        'already_active' => 'This discount is already enabled.',
        'already_inactive' => 'This discount is already disabled.',
        'used_delete' => 'A discount used on invoices cannot be deleted. You can disable it instead.',
        'plan_missing' => 'The selected plan does not exist.',
        'fixed_not_below_price' => 'A fixed discount must be less than the plan price (:price).',
        'ended' => 'The discount end date has passed. Choose today or a later date, or disable the discount instead.',
    ],

    // Form validation (DiscountController).
    'validation' => [
        'status_required' => 'The discount status is required.',
        'status_boolean' => 'The discount status is invalid.',
        'name_required' => 'The discount name is required.',
        'name_max' => 'The discount name must not be longer than 100 characters.',
        'type_required' => 'The discount type is required.',
        'type_in' => 'The discount type is invalid.',
        'percent_required' => 'The percentage is required for a percentage discount.',
        'percent_prohibited' => 'Do not enter a percentage for a fixed amount discount.',
        'percent_numeric' => 'The percentage must be a number.',
        'percent_decimal' => 'The percentage must have at most two decimal places.',
        'percent_regex' => 'The percentage must be written in digits only, e.g. 10 or 12.5.',
        'percent_gt' => 'The percentage must be greater than zero.',
        'percent_lt' => 'The percentage must be less than 100%.',
        'fixed_required' => 'The amount is required for a fixed amount discount.',
        'fixed_prohibited' => 'Do not enter an amount for a percentage discount.',
        'fixed_numeric' => 'The amount must be a number.',
        'fixed_decimal' => 'The amount must have at most two decimal places.',
        'fixed_regex' => 'The amount must be written in digits only, e.g. 20 or 20.50.',
        'fixed_gt' => 'The amount must be greater than zero.',
        'fixed_max' => 'The amount must not be greater than 99,999,999.99.',
        'plan_integer' => 'The selected plan is invalid.',
        'plan_exists' => 'The selected plan does not exist.',
        'from_format' => 'The start date must be in the format YYYY-MM-DD.',
        'until_format' => 'The end date must be in the format YYYY-MM-DD.',
        'until_after' => 'The end date must be on or after the start date.',
        'notes_max' => 'The notes must not be longer than 500 characters.',
        'string' => 'The value entered in this field is invalid.',
    ],
];
