<?php

return [
    'not_configured' => 'Online payment is not configured yet. An administrator must configure a payment gateway.',
    'init_failed' => 'Could not connect to the payment gateway.',
    'not_verified' => 'The payment was not verified.',
    'verify_failed' => 'The gateway did not verify the payment.',
    'coupon_invalid' => 'The coupon code is not valid.',
    'coupon_used' => 'This coupon code has reached its limit.',
    'coupon_min' => 'This coupon needs an order of at least :amount Toman.',
    'not_payable' => 'This item cannot be paid online.',
    'already_owned' => 'You already own this course.',
    'already_paid' => 'This order is already paid.',
    'invalid_callback' => 'The payment callback data is not valid.',
    'paid' => 'Payment verified successfully.',
    'failed' => 'The payment was not completed.',
    'verifying' => 'Payment verification is in progress. Refresh this page in a moment. Do not pay again.',
    'reconciliation_required' => 'The payment provider confirmed this payment, but the order needs manual review. Do not submit another payment for this order. Support will contact you or review your request.',
    'reconciliation_title' => 'Payment confirmed — review required',
    'reconciliation_body' => 'The payment provider confirmed your payment. The order could not be completed automatically, for example because it expired or was cancelled during verification. Do not pay again for this order. Keep this reference and contact support for reconciliation.',
    'reconciliation_support' => 'Contact support',
];
