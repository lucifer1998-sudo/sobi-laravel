<?php

/*
|--------------------------------------------------------------------------
| Email Copy
|--------------------------------------------------------------------------
|
| Wording for the mail people receive. The admin notifications are written
| in English on purpose, since they go to the team. Anything sent to a
| visitor is translated, because they chose the language on the site.
|
*/

return [

    'lead_received' => [
        'subject' => 'We got your message',
        'preheader' => 'Thanks for getting in touch. Here is a copy of what you sent.',
        'badge' => 'Message received',
        'heading' => 'Thanks for getting in touch',
        'intro' => 'We have your message and someone from the team will get back to you shortly. Here is a copy of what you sent us.',
        'name' => 'Name',
        'email' => 'Email',
        'phone' => 'Phone',
        'message' => 'Message',
        'no_message' => 'No message.',
        'closing' => 'If you need to add anything, just reply to this email.',
        'cta' => 'Browse our stays',
    ],

    'welcome' => [
        'subject' => 'Your Sobi account is ready',
        'heading' => 'Welcome to Sobi, :name',
        'body' => 'We have set up a Sobi account for you. Choose a password to sign in.',
        'expires' => 'The link works for 7 days.',
        'email' => 'Your email',
        'button' => 'Set your password',
        'footnote' => 'If you weren\'t expecting this, you can ignore this email or reply and let us know.',
    ],

    'reset_password' => [
        'subject' => 'Reset your Sobi password',
        'heading' => 'Reset your password',
        'body' => 'We got a request to reset the password for your Sobi account. Choose a new one with the button below.',
        'expires' => 'The link works for 60 minutes.',
        'button' => 'Choose a new password',
        'footnote' => 'If you didn\'t ask for this, you can ignore this email. Your password won\'t change.',
    ],

    'bookings' => [
        'reference' => 'Booking',
        'listing' => 'Place',
        'dates' => 'Dates',
        'reply_for_help' => 'Questions? Just reply to this email.',

        'verification' => [
            'subject' => 'Please verify your ID for booking {reference}',
            'badge' => 'One more step',
            'heading' => 'Verify your ID',
            'body' => "Hi {name},\n\nThanks for booking {listing}. Before your stay is confirmed, we need to check the ID of the person who booked. It only takes a minute: upload a clear photo of a government-issued ID, such as a passport or driver's licence.\n\nPlease do this within {hours} hours, by {deadline}.",
            'cta' => 'Upload my ID',
            'footnote' => 'If we don\'t receive your ID by :deadline, the booking is cancelled and refunded, minus the non-refundable fee in the cancellation policy and the card processing fees.',
        ],

        'lapsed' => [
            'subject' => 'Booking :reference has been cancelled',
            'badge' => 'Booking cancelled',
            'heading' => 'Your booking has been cancelled',
            'body' => 'We didn\'t receive your ID within the verification window, so the booking has been cancelled and the dates released.',
            'refund' => 'We will refund :amount to your card, which is what you paid minus the non-refundable fee in the cancellation policy and the card processing fees. It can take a few days to appear.',
        ],

        'payment_failed' => [
            'subject' => 'A payment for booking :reference didn\'t go through',
            'badge' => 'Payment problem',
            'heading' => 'We couldn\'t take a scheduled payment',
            'body' => 'The scheduled payment of :amount for your stay was declined by your bank. Please reply to this email and we\'ll sort it out with you.',
        ],
    ],

];
