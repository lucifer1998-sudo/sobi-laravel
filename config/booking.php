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
    | Starting values for the admin-editable settings (App\Models\Setting).
    | A saved setting always wins over these.
    */
    'defaults' => [
        'acceptance_mode' => 'auto',
        'verification_hours' => 24,
        'non_refundable_percent' => 10,
        'notification_emails' => [],
    ],

];
