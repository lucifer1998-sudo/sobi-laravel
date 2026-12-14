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

    'condition' => [
        'instructions' => "Complete this checklist within three days of moving in. Go room by room: mark what's in good condition, and describe anything that needs attention or is damaged, with photos. Be specific and detailed. We review it with you and sign it, and each of us keeps a copy. It's used at the pre-move-out inspection and when deciding whether any of the deposit is kept for cleaning or repairs.",
        'acknowledgment' => 'I acknowledge that all smoke detectors, carbon monoxide detectors and fire extinguishers were tested in my presence and found to be in working order, and that the testing was explained to me. I agree to test all detectors at least once a month and to report any problems to the landlord or manager in writing.',
    ],

    'bookings' => [
        'reference' => 'Booking',
        'listing' => 'Place',
        'dates' => 'Dates',
        'pay_now' => 'Pay now',
        'reply_for_help' => 'Questions? Just reply to this email.',

        'verification' => [
            'subject' => 'Please verify your ID for booking {reference}',
            'badge' => 'One more step',
            'heading' => 'Verify your ID',
            'body' => "Hi {name},\n\nThanks for booking {listing}. Before your stay is confirmed, we need to check the ID of the person who booked. It only takes a minute: upload a clear photo of a government-issued ID, such as a passport or driver's licence.\n\nPlease do this within {hours} hours, by {deadline}.",
            'cta' => 'Upload my ID',
            'footnote' => 'If we don\'t receive your ID by :deadline, the booking is cancelled and refunded, minus the non-refundable fee in the cancellation policy and the card processing fees.',
        ],

        'application_received' => [
            'subject' => 'We received your application for {listing}',
            'badge' => 'Application started',
            'heading' => 'Thanks for applying',
            'body' => "Hi {name},\n\nThanks for applying to stay at {listing} for {dates}. Nothing has been charged.\n\nNext, fill in the rental application with the button below and upload your documents, including a photo of your ID. We review it once it's in. If you're approved, we'll email you a link to pay the move-in payment, which includes the application fee.\n\nThe dates stay open to others until a guest is approved and pays, so the sooner you finish, the better.",
            'cta' => 'Fill in the application',
        ],

        'application_approved' => [
            'subject' => 'You\'re approved for {listing}: complete your booking',
            'badge' => 'Approved',
            'heading' => 'Your application is approved',
            'body' => "Hi {name},\n\nGood news: your application to stay at {listing} for {dates} is approved.\n\nTo book the stay, pay the move-in payment of {amount} by {deadline}. The dates aren't yours until it's paid, and another approved guest could book them first.",
            'cta' => 'Complete my booking',
        ],

        'booking_confirmed' => [
            'subject' => 'Your stay at {listing} is booked',
            'badge' => 'Booked',
            'heading' => 'Your stay is booked',
            'body' => "Hi {name},\n\nWe've received your payment of {amount}, so your stay at {listing} for {dates} is booked. The dates are yours.\n\nYou'll find the payment schedule and everything else about your stay in My Bookings.",
            'cta' => 'View my booking',
        ],

        'zelle_instructions' => [
            'subject' => 'How to pay for {listing} by Zelle',
            'badge' => 'Pay by Zelle',
            'heading' => 'Send your payment by Zelle',
            'body' => "Hi {name},\n\nTo book {listing} for {dates}, send {amount} by Zelle to {zelle_recipient} ({zelle_handle}). Put your booking reference, {reference}, in the memo so we can match it.\n\n{zelle_note}\n\nWe'll email you once it arrives and the stay is booked. Until then the dates aren't held, and another approved guest who pays first would get them.",
            'pay_reference' => 'Memo',
        ],

        'zelle_rent_due' => [
            'subject' => 'Rent of {amount} is due on {due_date}',
            'badge' => 'Rent reminder',
            'heading' => 'Your rent is due soon',
            'body' => "Hi {name},\n\nYour rent of {amount} for {listing} is due on {due_date}. Please send it by Zelle to {zelle_recipient} ({zelle_handle}), with your booking reference {reference} in the memo.",
        ],

        'condition_statement' => [
            'subject' => 'Your condition statement for {listing}',
            'badge' => 'Before you move in',
            'heading' => 'Check the apartment\'s condition',
            'body' => "Hi {name},\n\nYour stay at {listing} starts on {check_in}. Please go through the apartment's condition statement within three days of moving in: room by room, mark what's fine and describe anything that isn't, with photos.\n\nIt protects you: it's what the apartment is compared with when you move out and the deposit is returned. Most rooms take a few seconds if everything is in order.",
            'cta' => 'Fill in the condition statement',
        ],

        'condition_statement_signed' => [
            'subject' => 'Your signed condition statement for {listing}',
            'badge' => 'Signed',
            'heading' => 'Your condition statement is signed',
            'body' => "Hi {name},\n\nWe've countersigned the condition statement for your stay at {listing}. The signed copy is attached; please keep it for your records.",
        ],

        'review_request' => [
            'subject' => 'How was your stay at {listing}?',
            'badge' => 'Your review',
            'heading' => 'How was your stay?',
            'body' => "Hi {name},\n\nThanks for staying at {listing}. We'd love to hear how it went: a few stars and a couple of sentences help the next guests and help us get better.\n\nYou can leave a review for 14 days after check-out.",
            'cta' => 'Leave a review',
        ],

        'review_reminder' => [
            'subject' => 'A minute to review {listing}?',
            'badge' => 'Reminder',
            'heading' => 'Got a minute?',
            'body' => "Hi {name},\n\nA quick reminder that you can still review your stay at {listing}. It takes about a minute, and it helps the next guests choose.\n\nYou can leave a review for 14 days after check-out.",
            'cta' => 'Leave a review',
        ],

        'review_final' => [
            'subject' => 'Last reminder: review your stay at {listing}',
            'badge' => 'Last reminder',
            'heading' => 'How was {listing}?',
            'body' => "Hi {name},\n\nThis is our last reminder about your stay at {listing}. If you have a minute, we'd really like to hear how it went.\n\nWe won't email you about it again.",
            'cta' => 'Leave a review',
        ],

        'lapsed' => [
            'subject' => 'Booking {reference} has been cancelled',
            'badge' => 'Booking cancelled',
            'heading' => 'Your booking has been cancelled',
            'body' => "Hi {name},\n\nWe didn't receive your ID within the verification window, so your booking at {listing} has been cancelled and the dates released.\n\nWe will refund {amount} to your card, which is what you paid minus the non-refundable fee in the cancellation policy and the card processing fees. It can take a few days to appear.",
        ],

        'payment_failed' => [
            'subject' => 'A payment for booking {reference} didn\'t go through',
            'badge' => 'Payment problem',
            'heading' => 'We couldn\'t take a scheduled payment',
            'body' => "Hi {name},\n\nThe payment of {amount} due on {due_date} for your stay at {listing} was declined by your bank. Please reply to this email and we'll sort it out with you.",
        ],

        'rent_week' => [
            'subject' => 'Rent of {amount} is due on {due_date}',
            'badge' => 'Rent reminder',
            'heading' => 'Your rent is due soon',
            'body' => "Hi {name},\n\nJust a reminder that your rent of {amount} for {listing} is due on {due_date}. We'll charge it to the card or account saved with your booking on that day, so you don't need to do anything.\n\nIf your payment details have changed, reply to this email before then.",
        ],

        'rent_days' => [
            'subject' => 'Rent of {amount} is due on {due_date}',
            'badge' => 'Rent reminder',
            'heading' => 'Your rent is due in a few days',
            'body' => "Hi {name},\n\nYour rent of {amount} for {listing} is due on {due_date}. We'll charge it to the card or account saved with your booking on that day.\n\nIf your payment details have changed, reply to this email so the payment doesn't fail.",
        ],

        'rent_overdue' => [
            'subject' => 'Your rent for booking {reference} is overdue',
            'badge' => 'Payment overdue',
            'heading' => 'Your rent is still unpaid',
            'body' => "Hi {name},\n\nWe tried again to take your rent of {amount}, due on {due_date}, and it was declined again.\n\nPlease reply to this email to sort out the payment. If the rent stays unpaid, your reservation at {listing} may be cancelled.",
        ],

        'rent_final' => [
            'subject' => 'We need to hear from you about booking {reference}',
            'badge' => 'Final notice',
            'heading' => 'We need to hear from you',
            'body' => "Hi {name},\n\nYour rent of {amount}, due on {due_date}, is still unpaid after another attempt.\n\nPlease reply to this email or make the payment as soon as possible. Otherwise your reservation at {listing} will be cancelled.",
        ],
    ],

];
