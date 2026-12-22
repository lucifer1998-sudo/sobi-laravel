<?php

/*
|--------------------------------------------------------------------------
| Application Messages
|--------------------------------------------------------------------------
|
| The copy the API sends back for the frontend to show people. Validation
| errors live in validation.php, this is everything else.
|
*/

return [

    'lead_received' => 'Our team has received your message and will be in touch with you shortly.',
    'recaptcha_failed' => 'We couldn\'t confirm you\'re not a robot. Please try again, and if it keeps happening, refresh the page or turn off any ad blocker.',

    'application_received' => 'Your application is in. Upload your documents to finish up.',
    'documents_uploaded' => ':count document uploaded.|:count documents uploaded.',
    'application_deleted' => 'Application deleted successfully.',
    'signature_unreadable' => 'The signature could not be read. Please sign again.',
    'no_application_access' => 'You do not have access to rental applications.',
    'owner_only_delete' => 'Only an owner can delete a rental application.',

    'content_saved' => 'Changes saved.',
    'unknown_section' => 'That page section does not exist.',
    'no_content_access' => 'You do not have access to the content editor.',

    'unknown_locale' => 'That language is not one we publish in.',
    'translation_saved' => 'Translation saved.',

    'verification_closed' => "This booking doesn't need any more documents.",
    'application_link_closed' => "This booking doesn't take a rental application any more.",

    'move_in' => [
        'already_booked' => 'This stay is already booked.',
        'dates_taken' => 'Sorry, these dates have been booked by another guest.',
        'approval_lapsed' => 'The time to pay for this approval has run out. Reply to your approval email if you still want the stay.',
        'not_approved' => 'This application hasn\'t been approved yet.',
        'zelle_sent' => 'You\'ve told us the Zelle payment is sent. We\'ll email you once it arrives.',
    ],
    'outstanding' => [
        'already_paid' => 'This payment is already paid or on its way.',
        'not_open' => 'This booking is no longer open.',
        'not_due' => 'This payment isn\'t due yet.',
    ],
    'condition' => [
        'too_many_photos' => 'That item already has the most photos it can take.',
        'incomplete' => 'Some items still need an answer, or a note to say what\'s wrong.',
        'already_submitted' => 'This condition statement has already been sent.',
    ],
    'review' => [
        'closed' => 'This stay can\'t be reviewed: reviews open after check-out and close 14 days later, one per stay.',
    ],
];
