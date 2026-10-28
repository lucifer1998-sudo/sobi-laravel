<?php

/*
|--------------------------------------------------------------------------
| Email Copy
|--------------------------------------------------------------------------
|
| Le texte des e-mails que reçoivent les personnes. Les notifications
| internes restent en anglais, car elles sont destinées à l'équipe. Tout ce
| que reçoit un visiteur est traduit, puisqu'il a choisi la langue sur le site.
|
*/

return [

    'lead_received' => [
        'subject' => 'Nous avons bien reçu votre message',
        'preheader' => 'Merci de nous avoir écrit. Voici une copie de ce que vous nous avez envoyé.',
        'badge' => 'Message reçu',
        'heading' => 'Merci de nous avoir écrit',
        'intro' => 'Nous avons bien votre message et un membre de l\'équipe vous recontactera rapidement. Voici une copie de ce que vous nous avez envoyé.',
        'name' => 'Nom',
        'email' => 'E-mail',
        'phone' => 'Téléphone',
        'message' => 'Message',
        'no_message' => 'Aucun message.',
        'closing' => 'Si vous souhaitez ajouter quelque chose, répondez simplement à cet e-mail.',
        'cta' => 'Voir nos logements',
    ],

    'welcome' => [
        'subject' => 'Votre compte Sobi est prêt',
        'heading' => 'Bienvenue sur Sobi, :name',
        'body' => 'Nous avons créé un compte Sobi pour vous. Choisissez un mot de passe pour vous connecter.',
        'expires' => 'Le lien est valable 7 jours.',
        'email' => 'Votre adresse e-mail',
        'button' => 'Choisir votre mot de passe',
        'footnote' => 'Si vous ne vous attendiez pas à ce message, vous pouvez l\'ignorer ou nous répondre.',
    ],

    'reset_password' => [
        'subject' => 'Réinitialisez votre mot de passe Sobi',
        'heading' => 'Réinitialisez votre mot de passe',
        'body' => 'Nous avons reçu une demande de réinitialisation du mot de passe de votre compte Sobi. Choisissez-en un nouveau avec le bouton ci-dessous.',
        'expires' => 'Le lien est valable 60 minutes.',
        'button' => 'Choisir un nouveau mot de passe',
        'footnote' => 'Si vous n\'êtes pas à l\'origine de cette demande, vous pouvez ignorer cet e-mail. Votre mot de passe ne changera pas.',
    ],

    'bookings' => [
        'reference' => 'Réservation',
        'listing' => 'Logement',
        'dates' => 'Dates',
        'reply_for_help' => 'Une question ? Répondez simplement à cet e-mail.',

        'verification' => [
            'subject' => 'Vérifiez votre identité pour la réservation {reference}',
            'badge' => 'Une dernière étape',
            'heading' => 'Vérifiez votre identité',
            'body' => "Bonjour {name},\n\nMerci d'avoir réservé {listing}. Avant de confirmer votre séjour, nous devons vérifier l'identité de la personne qui a réservé. Cela ne prend qu'une minute : envoyez une photo nette d'une pièce d'identité officielle, comme un passeport ou un permis de conduire.\n\nMerci de le faire dans les {hours} heures, avant le {deadline}.",
            'cta' => 'Envoyer ma pièce d\'identité',
            'footnote' => 'Si nous ne recevons pas votre pièce d\'identité avant le :deadline, la réservation est annulée et remboursée, moins les frais non remboursables prévus par les conditions d\'annulation et les frais de traitement de la carte.',
        ],

        'lapsed' => [
            'subject' => 'La réservation :reference a été annulée',
            'badge' => 'Réservation annulée',
            'heading' => 'Votre réservation a été annulée',
            'body' => 'Nous n\'avons pas reçu votre pièce d\'identité dans le délai prévu : la réservation a donc été annulée et les dates libérées.',
            'refund' => 'Nous vous rembourserons :amount sur votre carte, soit le montant payé moins les frais non remboursables prévus par les conditions d\'annulation et les frais de traitement de la carte. Cela peut prendre quelques jours.',
        ],

        'payment_failed' => [
            'subject' => 'Un paiement de la réservation :reference n\'a pas abouti',
            'badge' => 'Problème de paiement',
            'heading' => 'Nous n\'avons pas pu prélever un paiement programmé',
            'body' => 'Votre banque a refusé le paiement programmé de :amount pour votre séjour. Répondez à cet e-mail et nous trouverons une solution avec vous.',
        ],
    ],

];
