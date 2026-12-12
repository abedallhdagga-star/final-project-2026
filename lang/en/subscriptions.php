<?php

// Subscriptions: create, renew, freeze, unfreeze and cancel.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    // Subscription::statusLabel(); the stored values stay English.
    'status' => [
        'pending' => 'Pending payment',
        'active' => 'Active',
        'frozen' => 'Frozen',
        'expired' => 'Expired',
        'cancelled' => 'Cancelled',
    ],

    // The dashboard's create form.
    'form' => [
        'title' => 'Create a new subscription',
        'member' => 'Choose a member',
        'plan' => 'Choose a plan',
        'plan_option' => '{1} :name - :price (:days day)|[0,*] :name - :price (:days days)',
        'no_discount' => 'No discount',
        'all_plans' => 'All plans',
        'discount_note' => 'Discount note (optional)',
        'pay_now' => 'Pay now and activate the subscription',
        'submit' => 'Create subscription',
    ],

    // The dashboard's subscriptions table and row actions.
    'table' => [
        'title' => 'Subscriptions',
        'member' => 'Member',
        'plan' => 'Plan',
        'starts_at' => 'Start date',
        'ends_at' => 'End date',
        'status' => 'Status',
        'frozen_days' => 'Freeze days',
        'created_by' => 'Created by:',
        'cancelled' => 'Cancelled on :date by',
        'reason' => 'Reason:',
        'renew_discount' => 'Renewal discount',
        'renew' => 'Request renewal',
        'freeze' => 'Freeze',
        'unfreeze' => 'Unfreeze',
        'cancel' => 'Cancel subscription',
        'cancel_reason' => 'Cancellation reason',
        'cancel_submit' => 'Confirm subscription cancellation',
        'cancel_confirm' => 'Cancel this subscription now? Its unpaid invoices will be cancelled with it. Paid payments will not change and no refund will be created automatically.',
        'empty' => 'No subscriptions recorded.',
    ],

    // Success flashes (SubscriptionController). The "_with_discount"
    // variants add the applied discount from the invoice's snapshot.
    'flash' => [
        'created' => 'Subscription created.',
        'created_with_discount' => 'Subscription created. Discount “:name” (:value) applied: price :price, discount :discount, net :net.',
        'renewal_issued' => 'Renewal invoice created. The subscription will renew automatically once the payment is recorded.',
        'renewal_issued_with_discount' => 'Renewal invoice created. The subscription will renew automatically once the payment is recorded. Discount “:name” (:value) applied: price :price, discount :discount, net :net.',
        'frozen' => 'Subscription frozen.',
        'unfrozen' => 'Subscription unfrozen; the frozen days were added to the end date.',
        'cancelled' => 'Subscription cancelled. Paid payments did not change and no refund was created.',
    ],

    // Business rule refusals (SubscriptionService, CancellationService,
    // DiscountCalculator).
    'errors' => [
        'plan_inactive' => 'This plan is inactive and cannot be subscribed to.',
        'create_has_dues' => 'A new subscription cannot be created while earlier dues are unpaid. Unpaid amount: :amount',
        'method_required' => 'Choose a payment method when paying now.',
        'renew_has_dues' => 'The subscription cannot be renewed while earlier dues are unpaid. Unpaid amount: :amount',
        'renew_not_allowed' => 'A frozen or cancelled subscription cannot be renewed.',
        'freeze_active_only' => 'Only active subscriptions can be frozen.',
        'freeze_limit' => 'The maximum freeze days allowed by this plan have been used.',
        'not_frozen' => 'This subscription is not frozen.',
        'already_cancelled' => 'This subscription is already cancelled.',
        'cancel_expired' => 'An expired subscription cannot be cancelled.',
        'cancel_not_allowed' => 'This subscription cannot be cancelled.',
        'discount_missing' => 'The selected discount does not exist.',
        'discount_disabled' => 'This discount is disabled.',
        'discount_not_valid_today' => 'This discount is not valid today.',
        'discount_other_plan' => 'This discount does not apply to this plan.',
        'discount_below_cent' => 'This discount comes to less than one cent on the plan price, so it cannot be applied.',
        'discount_not_below_price' => 'The discount must be less than the plan price (:price).',
    ],
];
