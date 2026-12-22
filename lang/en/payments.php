<?php

return [
    'description' => 'Entropiq Premium subscription, :period',
    'period_monthly' => '1 month',
    'period_yearly' => '1 year',

    'processing' => 'Payment is being processed. Premium turns on as soon as the payment service confirms it.',
    'failed' => 'The payment was not completed and Premium is not active. If money was taken from your card anyway, write to :email and we will refund it or activate Premium.',

    'auto_renew_label' => 'I agree to automatic charges of :amount ₽ :period under the terms of the',
    'auto_renew_period_monthly' => 'once a month',
    'auto_renew_period_yearly' => 'once a year',
    'auto_renew_offer_link' => 'public offer',
    'offer_acceptance' => 'By tapping "Subscribe", you accept the',
    'offer_link' => 'public offer',

    'auto_renew_on' => 'Auto renewal is on. On :date, :amount ₽ will be charged to your card.',
    'auto_renew_off' => 'Auto renewal is off. Premium is active until :date, then the account moves to the free plan.',
    'auto_renew_soon' => 'Your subscription renews automatically in a few days: :amount ₽ will be charged on :date. You can turn auto renewal off below.',
    'disable_auto_renew' => 'Turn off auto renewal',
    'disable_auto_renew_confirm' => 'Turn off auto renewal? There will be no new charges, Premium stays until the end of the paid period.',
    'auto_renew_disabled' => 'Auto renewal is off. Premium stays until the end of the paid period.',

    'opt_out_alert_subject' => ':app: renewal payment #:payment was paid after opt out',
    'opt_out_alert_heading' => 'Renewal paid after opt out',
    'opt_out_alert_text' => 'Robokassa confirmed the charge of :amount ₽ for payment #:payment (subscription #:subscription), started before the buyer turned off auto renewal or deleted the account. The subscription was not renewed.',
    'opt_out_alert_refunded' => 'A refund of the whole amount was requested automatically, request :request. Robochecks cancel the receipt. payments:sync-refunds checks the refund state.',
    'opt_out_alert_refund_failed' => 'The automatic refund request failed. Refund by hand: php artisan payments:refund :payment.',
    'pending_renewal_note' => 'A charge for the new period has already started. If you turn off auto renewal and the payment goes through, the money will be returned automatically.',
    'pending_renewal_note_off' => 'A charge for the new period started before auto renewal was turned off. If the payment goes through, the money will be returned automatically.',

    'reminder_subject' => ':app: your subscription renews soon',
    'reminder_heading' => 'Your Premium subscription renews soon',
    'reminder_text' => 'On :date, :amount ₽ will be charged to your card for the next period of Entropiq Premium.',
    'reminder_cancel' => 'If you do not want to renew, turn off auto renewal in Settings, Subscription. Premium stays until the end of the paid period.',
    'reminder_button' => 'Manage subscription',

    'refund_alert_cancelled_subject' => ':app: refund request for payment #:payment was cancelled',
    'refund_alert_cancelled_heading' => 'Refund not made',
    'refund_alert_cancelled_text' => 'Robokassa reports that the refund request for :amount ₽ on payment #:payment (request :request of :date) was cancelled. The payment counts as paid again, and the user keeps Premium.',
    'refund_alert_cancelled_next' => 'If the refund is still needed, find the reason in the Robokassa account and create a new request with payments:refund.',
    'refund_alert_stuck_subject' => ':app: refund for payment #:payment is still processing',
    'refund_alert_stuck_heading' => 'Refund not finished',
    'refund_alert_stuck_text' => 'The refund request for :amount ₽ on payment #:payment (request :request of :date) has been processing for more than :days days. The user keeps Premium until the refund is done.',
    'refund_alert_stuck_next' => 'Check the request in the Robokassa account or contact their support.',
];
