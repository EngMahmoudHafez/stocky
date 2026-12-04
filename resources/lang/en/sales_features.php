<?php

// Phase 4 – W2-A: exchange, discount approval, audit log, customer price tiers.
return [
    // Exchange
    'exchange_reason_required' => 'Enter the reason for the exchange.',
    'exchange_no_returned' => 'Pick at least one item coming back from the original sale.',
    'exchange_no_new_items' => 'Add the new items the customer takes. If they take nothing, use a normal return.',
    'exchange_line_not_on_sale' => 'This line is not on the original sale.',
    'exchange_sale_not_found' => 'The original sale does not exist or was deleted.',
    'exchange_sale_not_completed' => 'The original sale is not completed; it cannot be exchanged.',
    'exchange_other_branch' => 'The original sale is from branch ":branch" and you have no access to it. The exchange must be done by someone with access to both branches.',
    'exchange_tracked_item' => '":name" is tracked by serial or batch; use a normal return and a new sale.',
    'exchange_difference_changed' => 'The exchange difference changed (server: :amount). Refresh and try again.',
    'exchange_overpaid' => 'The payment is more than the exchange difference (:amount).',
    'exchange_method_not_allowed' => 'This payment method is not available for exchanges. Use cash or another method.',
    'exchange_refund_mode' => 'Choose how the difference goes back to the customer: from the drawer or as credit.',
    'exchange_refund_permission' => 'You are not allowed to refund returns from the drawer.',
    'exchange_refund_cash_method' => 'Choose a cash payment method to refund the difference from the drawer.',
    'exchange_refund_cap' => 'The original sale is not fully paid: the most that can be refunded in cash is :amount. The rest must be customer credit.',
    'exchange_credit_permission' => 'You are not allowed to leave the exchange difference as customer credit.',
    'exchange_credit_walkin' => 'Credit cannot be left for the walk-in (default) customer. Choose a registered customer or refund from the drawer.',
    'exchange_locked' => 'This document is part of an exchange and cannot be edited or deleted on its own.',
    'exchange_failed' => 'The exchange could not be saved. Please try again.',
    'exchange_note' => 'Exchange from sale :ref — reason: :reason',
    'audit_forbidden' => 'You are not allowed to view the activity log.',
    'discount_needs_approval' => 'This discount is above your limit (line :line% / invoice :invoice%). A manager must approve it.',
    'discount_approval_invalid' => 'The manager approval is invalid, expired or already used. Ask for a new approval.',
    'discount_approver_invalid' => 'This manager cannot approve discounts (inactive, no permission, not in this branch, or no PIN set).',
    'discount_pin_wrong' => 'Wrong PIN. :left attempts left.',
    'discount_pin_locked' => 'The PIN is locked after too many wrong attempts. Try again in :minutes minutes.',
    'discount_pin_format' => 'The PIN must be 4 to 6 digits.',
    'discount_pin_password' => 'Wrong password.',
];
