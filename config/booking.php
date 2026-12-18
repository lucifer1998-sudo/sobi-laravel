<?php

return [

    /*
    | Stays this long or longer are long stays: rented by the calendar month,
    | with a rental application and condition statement, and never accepted
    | automatically. Shorter stays use the listing's payment terms. Fixed for
    | every listing, so it is not an admin setting.
    */
    'long_stay_nights' => 30,

    /*
    | Cancellation policies, after Vrbo's. Each rule refunds a percentage of
    | the stay when the guest cancels at least that many days before check-in;
    | the first rule that fits wins, and later than all of them means nothing
    | back. "custom" lets staff write their own rules per listing.
    */
    'cancellation_presets' => [
        'relaxed' => [['days_before' => 14, 'refund_percent' => 100], ['days_before' => 7, 'refund_percent' => 50]],
        'moderate' => [['days_before' => 30, 'refund_percent' => 100], ['days_before' => 14, 'refund_percent' => 50]],
        'firm' => [['days_before' => 60, 'refund_percent' => 100], ['days_before' => 30, 'refund_percent' => 50]],
        'strict' => [['days_before' => 60, 'refund_percent' => 100]],
        'no_refund' => [],
    ],

    // Shown as "Hosted by" on listings that have no host of their own: the
    // owner's Sobi account.
    'default_host_email' => env('DEFAULT_HOST_EMAIL', 'cam@blue-re.com'),

    // Until staff choose one for a listing.
    'default_cancellation' => ['short' => 'moderate', 'long' => 'firm'],

    /*
    | Starting values for the admin-editable settings (App\Models\Setting).
    | A saved setting always wins over these.
    */
    'defaults' => [
        'acceptance_mode' => 'auto',
        'verification_hours' => 24,
        'non_refundable_percent' => 10,
        // Hours an approved long-stay candidate has to pay before the approval lapses.
        'approval_hours' => 48,
        'notification_emails' => [],
    ],

];
