<?php

/*
|--------------------------------------------------------------------------
| Application Messages
|--------------------------------------------------------------------------
|
| Le texte que l'API renvoie pour que le frontend l'affiche. Les erreurs de
| validation sont dans validation.php, tout le reste est ici.
|
*/

return [

    'lead_received' => 'Nous avons bien reçu votre message et nous vous recontacterons rapidement.',
    'recaptcha_failed' => 'Nous n\'avons pas pu confirmer que vous n\'êtes pas un robot. Réessayez et, si cela continue, rechargez la page ou désactivez votre bloqueur de publicités.',

    'application_received' => 'Votre dossier est enregistré. Ajoutez vos documents pour terminer.',
    'documents_uploaded' => ':count document envoyé.|:count documents envoyés.',
    'application_deleted' => 'Dossier supprimé.',
    'signature_unreadable' => "La signature n'a pas pu être lue. Signez à nouveau.",
    'no_application_access' => "Vous n'avez pas accès aux dossiers de location.",
    'owner_only_delete' => 'Seul un propriétaire peut supprimer un dossier de location.',

    'content_saved' => 'Modifications enregistrées.',
    'unknown_section' => "Cette section de page n'existe pas.",
    'no_content_access' => "Vous n'avez pas accès à l'éditeur de contenu.",

    'unknown_locale' => 'Nous ne publions pas dans cette langue.',
    'translation_saved' => 'Traduction enregistrée.',

    'verification_closed' => "Cette réservation n'a plus besoin de documents.",
    'application_link_closed' => "Cette réservation n'accepte plus de dossier de location.",

    'move_in' => [
        'already_booked' => 'Ce séjour est déjà réservé.',
        'dates_taken' => 'Désolé, ces dates ont été réservées par un autre voyageur.',
        'approval_lapsed' => 'Le délai pour payer cette approbation est dépassé. Répondez à l\'e-mail d\'approbation si vous souhaitez toujours ce séjour.',
        'not_approved' => 'Cette demande n\'a pas encore été approuvée.',
        'zelle_sent' => 'Vous nous avez indiqué avoir envoyé le paiement Zelle. Nous vous écrirons dès sa réception.',
    ],
    'outstanding' => [
        'already_paid' => 'Ce paiement est déjà effectué ou en cours.',
        'not_open' => 'Cette réservation n\'est plus active.',
        'not_due' => 'Ce paiement n\'est pas encore dû.',
    ],
    'condition' => [
        'too_many_photos' => 'Cet élément a déjà le nombre maximum de photos.',
        'incomplete' => 'Certains éléments attendent encore une réponse, ou une note sur ce qui ne va pas.',
        'already_submitted' => 'Cet état des lieux a déjà été envoyé.',
    ],
    'review' => [
        'closed' => 'Ce séjour ne peut pas être évalué : les avis s\'ouvrent après le départ et ferment 14 jours plus tard, un par séjour.',
    ],
];
