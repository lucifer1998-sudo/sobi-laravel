<?php

/*
|--------------------------------------------------------------------------
| Email Copy
|--------------------------------------------------------------------------
|
| El texto de los correos que reciben las personas. Los avisos internos van
| en inglés a propósito, porque son para el equipo. Todo lo que recibe un
| visitante va traducido, porque él eligió el idioma en la web.
|
*/

return [

    'lead_received' => [
        'subject' => 'Hemos recibido tu mensaje',
        'preheader' => 'Gracias por escribirnos. Aquí tienes una copia de lo que nos has enviado.',
        'badge' => 'Mensaje recibido',
        'heading' => 'Gracias por escribirnos',
        'intro' => 'Ya tenemos tu mensaje y alguien del equipo se pondrá en contacto contigo en breve. Aquí tienes una copia de lo que nos has enviado.',
        'name' => 'Nombre',
        'email' => 'Correo electrónico',
        'phone' => 'Teléfono',
        'message' => 'Mensaje',
        'no_message' => 'Sin mensaje.',
        'closing' => 'Si quieres añadir algo, responde a este correo.',
        'cta' => 'Ver nuestros alojamientos',
    ],

    'welcome' => [
        'subject' => 'Tu cuenta de Sobi está lista',
        'heading' => 'Bienvenido a Sobi, :name',
        'body' => 'Hemos creado una cuenta de Sobi para ti. Elige una contraseña para iniciar sesión.',
        'expires' => 'El enlace funciona durante 7 días.',
        'email' => 'Tu correo electrónico',
        'button' => 'Crear tu contraseña',
        'footnote' => 'Si no esperabas este correo, puedes ignorarlo o responder para avisarnos.',
    ],

    'reset_password' => [
        'subject' => 'Restablece tu contraseña de Sobi',
        'heading' => 'Restablece tu contraseña',
        'body' => 'Hemos recibido una solicitud para restablecer la contraseña de tu cuenta de Sobi. Elige una nueva con el botón de abajo.',
        'expires' => 'El enlace funciona durante 60 minutos.',
        'button' => 'Elegir una nueva contraseña',
        'footnote' => 'Si no lo has solicitado, puedes ignorar este correo. Tu contraseña no cambiará.',
    ],

    'bookings' => [
        'reference' => 'Reserva',
        'listing' => 'Alojamiento',
        'dates' => 'Fechas',
        'reply_for_help' => '¿Tienes preguntas? Responde a este correo.',

        'verification' => [
            'subject' => 'Verifica tu identidad para la reserva {reference}',
            'badge' => 'Un paso más',
            'heading' => 'Verifica tu identidad',
            'body' => "Hola {name}:\n\nGracias por reservar {listing}. Antes de confirmar tu estancia necesitamos comprobar la identidad de la persona que ha reservado. Solo lleva un minuto: sube una foto clara de un documento oficial, como el pasaporte o el carné de conducir.\n\nHazlo en las próximas {hours} horas, antes del {deadline}.",
            'cta' => 'Subir mi documento',
            'footnote' => 'Si no recibimos tu documento antes del :deadline, la reserva se cancela y se reembolsa, menos la tarifa no reembolsable de la política de cancelación y las comisiones de procesamiento de la tarjeta.',
        ],

        'lapsed' => [
            'subject' => 'La reserva :reference se ha cancelado',
            'badge' => 'Reserva cancelada',
            'heading' => 'Tu reserva se ha cancelado',
            'body' => 'No recibimos tu documento dentro del plazo de verificación, así que la reserva se ha cancelado y las fechas han quedado libres.',
            'refund' => 'Te reembolsaremos :amount en tu tarjeta, que es lo que pagaste menos la tarifa no reembolsable de la política de cancelación y las comisiones de procesamiento de la tarjeta. Puede tardar unos días en aparecer.',
        ],

        'payment_failed' => [
            'subject' => 'Un pago de la reserva :reference no se ha completado',
            'badge' => 'Problema con el pago',
            'heading' => 'No pudimos cobrar un pago programado',
            'body' => 'Tu banco ha rechazado el pago programado de :amount de tu estancia. Responde a este correo y lo resolvemos contigo.',
        ],
    ],

];
