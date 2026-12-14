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

    'condition' => [
        'instructions' => "Remplissez cette liste dans les trois jours suivant votre arrivée. Pièce par pièce : indiquez ce qui est en bon état et décrivez ce qui demande une intervention ou est abîmé, avec des photos. Soyez précis et détaillé. Nous la vérifions avec vous et la signons, et chacun en garde une copie. Elle sert lors de l'inspection avant le départ et pour décider si une partie du dépôt est retenue pour le ménage ou des réparations.",
        'acknowledgment' => "Je reconnais que tous les détecteurs de fumée, détecteurs de monoxyde de carbone et extincteurs ont été testés en ma présence et fonctionnent, et que le test m'a été expliqué. Je m'engage à tester les détecteurs au moins une fois par mois et à signaler par écrit tout problème au propriétaire ou au gestionnaire.",
    ],

    'bookings' => [
        'reference' => 'Réservation',
        'listing' => 'Logement',
        'dates' => 'Dates',
        'pay_now' => 'Payer maintenant',
        'reply_for_help' => 'Une question ? Répondez simplement à cet e-mail.',

        'verification' => [
            'subject' => 'Vérifiez votre identité pour la réservation {reference}',
            'badge' => 'Une dernière étape',
            'heading' => 'Vérifiez votre identité',
            'body' => "Bonjour {name},\n\nMerci d'avoir réservé {listing}. Avant de confirmer votre séjour, nous devons vérifier l'identité de la personne qui a réservé. Cela ne prend qu'une minute : envoyez une photo nette d'une pièce d'identité officielle, comme un passeport ou un permis de conduire.\n\nMerci de le faire dans les {hours} heures, avant le {deadline}.",
            'cta' => 'Envoyer ma pièce d\'identité',
            'footnote' => 'Si nous ne recevons pas votre pièce d\'identité avant le :deadline, la réservation est annulée et remboursée, moins les frais non remboursables prévus par les conditions d\'annulation et les frais de traitement de la carte.',
        ],

        'application_received' => [
            'subject' => 'Nous avons reçu votre demande pour {listing}',
            'badge' => 'Demande commencée',
            'heading' => 'Merci pour votre demande',
            'body' => "Bonjour {name},\n\nMerci pour votre demande de séjour à {listing} pour {dates}. Rien n'a été prélevé.\n\nRemplissez maintenant le dossier de location avec le bouton ci-dessous et envoyez vos documents, dont une photo de votre pièce d'identité. Nous l'examinerons dès réception. Si votre demande est approuvée, nous vous enverrons un lien pour régler le paiement d'entrée, qui comprend les frais de dossier.\n\nLes dates restent ouvertes aux autres jusqu'à ce qu'un voyageur soit approuvé et paie : mieux vaut terminer rapidement.",
            'cta' => 'Remplir le dossier',
        ],

        'application_approved' => [
            'subject' => 'Votre demande pour {listing} est approuvée : finalisez votre réservation',
            'badge' => 'Approuvée',
            'heading' => 'Votre demande est approuvée',
            'body' => "Bonjour {name},\n\nBonne nouvelle : votre demande de séjour à {listing} pour {dates} est approuvée.\n\nPour réserver, réglez le paiement d'entrée de {amount} avant le {deadline}. Les dates ne sont à vous qu'une fois le paiement effectué, et un autre voyageur approuvé pourrait les réserver avant vous.",
            'cta' => 'Finaliser ma réservation',
        ],

        'booking_confirmed' => [
            'subject' => 'Votre séjour à {listing} est réservé',
            'badge' => 'Réservé',
            'heading' => 'Votre séjour est réservé',
            'body' => "Bonjour {name},\n\nNous avons bien reçu votre paiement de {amount} : votre séjour à {listing} pour {dates} est réservé. Les dates sont à vous.\n\nVous trouverez l'échéancier des paiements et tout le reste dans Mes réservations.",
            'cta' => 'Voir ma réservation',
        ],

        'zelle_instructions' => [
            'subject' => 'Comment payer {listing} par Zelle',
            'badge' => 'Paiement par Zelle',
            'heading' => 'Envoyez votre paiement par Zelle',
            'body' => "Bonjour {name},\n\nPour réserver {listing} pour {dates}, envoyez {amount} par Zelle à {zelle_recipient} ({zelle_handle}). Indiquez votre référence de réservation, {reference}, dans le libellé pour que nous puissions l'identifier.\n\n{zelle_note}\n\nNous vous écrirons dès réception, une fois le séjour réservé. D'ici là, les dates ne sont pas bloquées et un autre voyageur approuvé qui paie avant vous les obtiendrait.",
            'pay_reference' => 'Libellé',
        ],

        'zelle_rent_due' => [
            'subject' => 'Le loyer de {amount} est dû le {due_date}',
            'badge' => 'Rappel de loyer',
            'heading' => 'Votre loyer arrive bientôt à échéance',
            'body' => "Bonjour {name},\n\nVotre loyer de {amount} pour {listing} est dû le {due_date}. Merci de l'envoyer par Zelle à {zelle_recipient} ({zelle_handle}), avec votre référence de réservation {reference} dans le libellé.",
        ],

        'condition_statement' => [
            'subject' => 'Votre état des lieux pour {listing}',
            'badge' => 'Avant votre arrivée',
            'heading' => 'Vérifiez l\'état du logement',
            'body' => "Bonjour {name},\n\nVotre séjour à {listing} commence le {check_in}. Merci de remplir l'état des lieux dans les trois jours suivant votre arrivée : pièce par pièce, indiquez ce qui va bien et décrivez ce qui ne va pas, avec des photos.\n\nIl vous protège : c'est la référence au moment de votre départ et du remboursement du dépôt. Si tout est en ordre, chaque pièce ne prend que quelques secondes.",
            'cta' => 'Remplir l\'état des lieux',
        ],

        'condition_statement_signed' => [
            'subject' => 'Votre état des lieux signé pour {listing}',
            'badge' => 'Signé',
            'heading' => 'Votre état des lieux est signé',
            'body' => "Bonjour {name},\n\nNous avons contresigné l'état des lieux de votre séjour à {listing}. La copie signée est jointe ; conservez-la pour vos archives.",
        ],

        'review_request' => [
            'subject' => 'Comment s\'est passé votre séjour à {listing} ?',
            'badge' => 'Votre avis',
            'heading' => 'Comment s\'est passé votre séjour ?',
            'body' => "Bonjour {name},\n\nMerci d'avoir séjourné à {listing}. Nous aimerions savoir comment cela s'est passé : quelques étoiles et deux phrases aident les prochains voyageurs et nous aident à nous améliorer.\n\nVous pouvez laisser un avis pendant les 14 jours suivant votre départ.",
            'cta' => 'Laisser un avis',
        ],

        'review_reminder' => [
            'subject' => 'Une minute pour donner votre avis sur {listing} ?',
            'badge' => 'Rappel',
            'heading' => 'Vous avez une minute ?',
            'body' => "Bonjour {name},\n\nPetit rappel : vous pouvez encore donner votre avis sur votre séjour à {listing}. Cela prend environ une minute et aide les prochains voyageurs à choisir.\n\nVous pouvez laisser un avis pendant les 14 jours suivant votre départ.",
            'cta' => 'Laisser un avis',
        ],

        'review_final' => [
            'subject' => 'Dernier rappel : donnez votre avis sur {listing}',
            'badge' => 'Dernier rappel',
            'heading' => "Comment s'est passé {listing} ?",
            'body' => "Bonjour {name},\n\nC'est notre dernier rappel concernant votre séjour à {listing}. Si vous avez une minute, nous aimerions beaucoup savoir comment cela s'est passé.\n\nNous ne vous écrirons plus à ce sujet.",
            'cta' => 'Laisser un avis',
        ],

        'lapsed' => [
            'subject' => 'La réservation {reference} a été annulée',
            'badge' => 'Réservation annulée',
            'heading' => 'Votre réservation a été annulée',
            'body' => "Bonjour {name},\n\nNous n'avons pas reçu votre pièce d'identité dans le délai prévu : votre réservation à {listing} a donc été annulée et les dates libérées.\n\nNous vous rembourserons {amount} sur votre carte, soit le montant payé moins les frais non remboursables prévus par les conditions d'annulation et les frais de traitement de la carte. Cela peut prendre quelques jours.",
        ],

        'payment_failed' => [
            'subject' => 'Un paiement de la réservation {reference} n\'a pas abouti',
            'badge' => 'Problème de paiement',
            'heading' => 'Nous n\'avons pas pu prélever un paiement programmé',
            'body' => "Bonjour {name},\n\nVotre banque a refusé le paiement de {amount} dû le {due_date} pour votre séjour à {listing}. Répondez à cet e-mail et nous trouverons une solution avec vous.",
        ],

        'rent_week' => [
            'subject' => 'Le loyer de {amount} est dû le {due_date}',
            'badge' => 'Rappel de loyer',
            'heading' => 'Votre loyer arrive bientôt à échéance',
            'body' => "Bonjour {name},\n\nPour rappel, votre loyer de {amount} pour {listing} est dû le {due_date}. Nous le prélèverons ce jour-là sur la carte ou le compte enregistré avec votre réservation : vous n'avez rien à faire.\n\nSi vos informations de paiement ont changé, répondez à cet e-mail avant cette date.",
        ],

        'rent_days' => [
            'subject' => 'Le loyer de {amount} est dû le {due_date}',
            'badge' => 'Rappel de loyer',
            'heading' => 'Votre loyer est dû dans quelques jours',
            'body' => "Bonjour {name},\n\nVotre loyer de {amount} pour {listing} est dû le {due_date}. Nous le prélèverons ce jour-là sur la carte ou le compte enregistré avec votre réservation.\n\nSi vos informations de paiement ont changé, répondez à cet e-mail pour éviter un échec du paiement.",
        ],

        'rent_overdue' => [
            'subject' => 'Le loyer de la réservation {reference} est en retard',
            'badge' => 'Paiement en retard',
            'heading' => 'Votre loyer n\'est toujours pas payé',
            'body' => "Bonjour {name},\n\nNous avons de nouveau tenté de prélever votre loyer de {amount}, dû le {due_date}, et il a encore été refusé.\n\nRépondez à cet e-mail pour régler le paiement. Si le loyer reste impayé, votre réservation à {listing} pourra être annulée.",
        ],

        'rent_final' => [
            'subject' => 'Nous devons avoir de vos nouvelles concernant la réservation {reference}',
            'badge' => 'Dernier avis',
            'heading' => 'Nous devons avoir de vos nouvelles',
            'body' => "Bonjour {name},\n\nVotre loyer de {amount}, dû le {due_date}, est toujours impayé après une nouvelle tentative.\n\nRépondez à cet e-mail ou effectuez le paiement au plus vite. Sinon, votre réservation à {listing} sera annulée.",
        ],
    ],

];
