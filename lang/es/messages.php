<?php

/*
|--------------------------------------------------------------------------
| Application Messages
|--------------------------------------------------------------------------
|
| La copia que la API devuelve para que el frontend la muestre. Los errores
| de validación están en validation.php, aquí va todo lo demás.
|
*/

return [

    'lead_received' => 'Hemos recibido tu mensaje y nos pondremos en contacto contigo en breve.',
    'recaptcha_failed' => 'No pudimos confirmar que no eres un robot. Inténtalo de nuevo y, si sigue pasando, recarga la página o desactiva el bloqueador de anuncios.',

    'application_received' => 'Ya tenemos tu solicitud. Sube tus documentos para terminar.',
    'documents_uploaded' => ':count documento subido.|:count documentos subidos.',
    'application_deleted' => 'Solicitud eliminada.',
    'signature_unreadable' => 'No se ha podido leer la firma. Vuelve a firmar.',
    'no_application_access' => 'No tienes acceso a las solicitudes de alquiler.',
    'owner_only_delete' => 'Solo un propietario puede eliminar una solicitud de alquiler.',

    'content_saved' => 'Cambios guardados.',
    'unknown_section' => 'Esa sección de la página no existe.',
    'no_content_access' => 'No tienes acceso al editor de contenido.',

    'unknown_locale' => 'No publicamos en ese idioma.',
    'translation_saved' => 'Traducción guardada.',

    'verification_closed' => 'Esta reserva ya no necesita más documentos.',
    'application_link_closed' => 'Esta reserva ya no admite una solicitud de alquiler.',

    'move_in' => [
        'already_booked' => 'Esta estancia ya está reservada.',
        'dates_taken' => 'Lo sentimos, otro huésped ha reservado estas fechas.',
        'approval_lapsed' => 'El plazo para pagar esta aprobación ha terminado. Responde al correo de aprobación si todavía quieres la estancia.',
        'not_approved' => 'Esta solicitud aún no ha sido aprobada.',
        'zelle_sent' => 'Nos has dicho que ya enviaste el pago por Zelle. Te escribiremos cuando llegue.',
    ],
    'outstanding' => [
        'already_paid' => 'Este pago ya está hecho o en camino.',
        'not_open' => 'Esta reserva ya no está activa.',
        'not_due' => 'Este pago aún no vence.',
    ],
    'condition' => [
        'too_many_photos' => 'Ese elemento ya tiene el máximo de fotos.',
        'incomplete' => 'Algunos elementos aún necesitan una respuesta, o una nota que diga qué está mal.',
        'already_submitted' => 'Esta declaración ya se ha enviado.',
    ],
    'review' => [
        'closed' => 'No se puede opinar sobre esta estancia: las opiniones se abren tras la salida y se cierran 14 días después, una por estancia.',
    ],
];
