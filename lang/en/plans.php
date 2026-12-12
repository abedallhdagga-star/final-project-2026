<?php

// Plans management (dashboard forms, PlanController, PlanService).
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Plan::statusLabel().
    'status' => [
        'active' => 'Active',
        'inactive' => 'Inactive',
    ],

    // The dashboard's add/edit forms and plans table.
    'form' => [
        'add_title' => 'Add a new plan',
        'name' => 'Plan name',
        'price' => 'Price',
        'duration_days' => 'Duration in days',
        'max_freeze_days' => 'Allowed freeze days',
        'description' => 'Description (optional)',
        'add' => 'Add plan',
    ],
    'table' => [
        'title' => 'Plans',
        'plan' => 'Plan',
        'description' => 'Description',
        'price' => 'Price',
        'duration' => 'Duration',
        'freeze_days' => 'Freeze days',
        'status' => 'Status',
        'days' => '{1} :days day|[0,*] :days days',
        'empty' => 'No plans.',
    ],
    'confirm' => [
        'deactivate' => 'Deactivate this plan? It will not be offered for new subscriptions, and current subscriptions will not change.',
        'delete' => 'Delete this plan permanently? A plan linked to any subscription cannot be deleted; deactivate it instead.',
    ],

    // Success flashes (PlanController).
    'flash' => [
        'created' => 'Plan added.',
        'updated' => 'Plan updated. Earlier subscriptions and payments did not change.',
        'activated' => 'Plan activated.',
        'deactivated' => 'Plan deactivated. It will not be offered for new subscriptions, and current subscriptions did not change.',
        'deleted' => 'Plan deleted.',
    ],

    // Business rule refusals (PlanService).
    'errors' => [
        'already_active' => 'This plan is already active.',
        'already_inactive' => 'This plan is already inactive.',
        'delete_has_subscriptions' => 'This plan cannot be deleted because it is linked to subscriptions (even expired or cancelled ones). You can deactivate it instead.',
        'delete_has_discounts' => 'This plan cannot be deleted because it is linked to discounts. Delete those discounts or change their plan first, or deactivate the plan instead.',
    ],

    // Form validation (PlanController::validatePlan).
    'validation' => [
        'name_required' => 'The plan name is required.',
        'name_max' => 'The plan name must not be longer than 255 characters.',
        'description_max' => 'The description must not be longer than 1000 characters.',
        'price_required' => 'The price is required.',
        'price_numeric' => 'The price must be a number.',
        'price_decimal' => 'The price must have at most two decimal places.',
        'price_gt' => 'The price must be greater than zero.',
        'price_max' => 'The price must not be greater than 99,999,999.99.',
        'duration_required' => 'The plan duration is required.',
        'duration_integer' => 'The plan duration must be a whole number of days.',
        'duration_min' => 'The plan duration must be at least one day.',
        'duration_max' => 'The plan duration must not be more than 3650 days.',
        'freeze_required' => 'The number of allowed freeze days is required.',
        'freeze_integer' => 'Freeze days must be a whole number.',
        'freeze_min' => 'Freeze days cannot be negative.',
        'freeze_max' => 'Freeze days must not be more than 365 days.',
        'freeze_lte' => 'Freeze days must not be more than the plan duration.',
        'string' => 'The value entered in this field is invalid.',
    ],
];
