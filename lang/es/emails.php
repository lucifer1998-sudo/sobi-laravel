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

    'condition' => [
        'instructions' => 'Completa esta lista en los tres días siguientes a tu llegada. Ve habitación por habitación: marca lo que está en buen estado y describe lo que necesita atención o está dañado, con fotos. Sé concreto y detallado. La revisamos contigo y la firmamos, y cada parte guarda una copia. Se usa en la inspección previa a la salida y para decidir si se retiene parte del depósito por limpieza o reparaciones.',
        'acknowledgment' => 'Confirmo que todos los detectores de humo, detectores de monóxido de carbono y extintores se probaron en mi presencia y funcionan, y que se me explicó la prueba. Me comprometo a probar los detectores al menos una vez al mes y a comunicar por escrito cualquier problema al propietario o gestor.',
    ],

    'bookings' => [
        'reference' => 'Reserva',
        'listing' => 'Alojamiento',
        'dates' => 'Fechas',
        'pay_now' => 'Pagar ahora',
        'reply_for_help' => '¿Tienes preguntas? Responde a este correo.',

        'verification' => [
            'subject' => 'Verifica tu identidad para la reserva {reference}',
            'badge' => 'Un paso más',
            'heading' => 'Verifica tu identidad',
            'body' => "Hola {name}:\n\nGracias por reservar {listing}. Antes de confirmar tu estancia necesitamos comprobar la identidad de la persona que ha reservado. Solo lleva un minuto: sube una foto clara de un documento oficial, como el pasaporte o el carné de conducir.\n\nHazlo en las próximas {hours} horas, antes del {deadline}.",
            'cta' => 'Subir mi documento',
            'footnote' => 'Si no recibimos tu documento antes del :deadline, la reserva se cancela y se reembolsa, menos la tarifa no reembolsable de la política de cancelación y las comisiones de procesamiento de la tarjeta.',
        ],

        'application_received' => [
            'subject' => 'Hemos recibido tu solicitud para {listing}',
            'badge' => 'Solicitud iniciada',
            'heading' => 'Gracias por tu solicitud',
            'body' => "Hola {name}:\n\nGracias por solicitar una estancia en {listing} para {dates}. No se ha cobrado nada.\n\nAhora rellena la solicitud de alquiler con el botón de abajo y sube tus documentos, incluida una foto de tu documento de identidad. La revisaremos en cuanto la recibamos. Si te aprobamos, te enviaremos un enlace para pagar el pago de entrada, que incluye la tarifa de solicitud.\n\nLas fechas siguen disponibles para otros hasta que un huésped sea aprobado y pague, así que cuanto antes termines, mejor.",
            'cta' => 'Rellenar la solicitud',
        ],

        'application_approved' => [
            'subject' => 'Has sido aprobado para {listing}: completa tu reserva',
            'badge' => 'Aprobada',
            'heading' => 'Tu solicitud ha sido aprobada',
            'body' => "Hola {name}:\n\nBuenas noticias: tu solicitud para alojarte en {listing} durante {dates} ha sido aprobada.\n\nPara reservar la estancia, paga el pago de entrada de {amount} antes del {deadline}. Las fechas no son tuyas hasta que esté pagado, y otro huésped aprobado podría reservarlas antes.",
            'cta' => 'Completar mi reserva',
        ],

        'booking_confirmed' => [
            'subject' => 'Tu estancia en {listing} está reservada',
            'badge' => 'Reservada',
            'heading' => 'Tu estancia está reservada',
            'body' => "Hola {name}:\n\nHemos recibido tu pago de {amount}, así que tu estancia en {listing} para {dates} está reservada. Las fechas son tuyas.\n\nEn Mis reservas encontrarás el calendario de pagos y todo lo demás sobre tu estancia.",
            'cta' => 'Ver mi reserva',
        ],

        'zelle_instructions' => [
            'subject' => 'Cómo pagar {listing} con Zelle',
            'badge' => 'Pago con Zelle',
            'heading' => 'Envía tu pago con Zelle',
            'body' => "Hola {name}:\n\nPara reservar {listing} para {dates}, envía {amount} por Zelle a {zelle_recipient} ({zelle_handle}). Pon tu referencia de reserva, {reference}, en el concepto para que podamos identificarlo.\n\n{zelle_note}\n\nTe escribiremos cuando llegue y la estancia esté reservada. Hasta entonces las fechas no están reservadas y otro huésped aprobado que pague antes se las quedaría.",
            'pay_reference' => 'Concepto',
        ],

        'zelle_rent_due' => [
            'subject' => 'El alquiler de {amount} vence el {due_date}',
            'badge' => 'Recordatorio de alquiler',
            'heading' => 'Tu alquiler vence pronto',
            'body' => "Hola {name}:\n\nTu alquiler de {amount} de {listing} vence el {due_date}. Envíalo por Zelle a {zelle_recipient} ({zelle_handle}), con tu referencia de reserva {reference} en el concepto.",
        ],

        'condition_statement' => [
            'subject' => 'Tu declaración del estado de {listing}',
            'badge' => 'Antes de mudarte',
            'heading' => 'Revisa el estado del apartamento',
            'body' => "Hola {name}:\n\nTu estancia en {listing} empieza el {check_in}. Revisa la declaración del estado del apartamento en los tres días siguientes a tu llegada: habitación por habitación, marca lo que está bien y describe lo que no, con fotos.\n\nTe protege: es con lo que se compara el apartamento cuando te vas y se devuelve el depósito. Si todo está en orden, cada habitación lleva unos segundos.",
            'cta' => 'Rellenar la declaración',
        ],

        'condition_statement_signed' => [
            'subject' => 'Tu declaración del estado de {listing}, firmada',
            'badge' => 'Firmada',
            'heading' => 'Tu declaración del estado está firmada',
            'body' => "Hola {name}:\n\nHemos firmado la declaración del estado de tu estancia en {listing}. Adjuntamos la copia firmada; guárdala para tus registros.",
        ],

        'review_request' => [
            'subject' => '¿Qué tal tu estancia en {listing}?',
            'badge' => 'Tu opinión',
            'heading' => '¿Qué tal tu estancia?',
            'body' => "Hola {name}:\n\nGracias por alojarte en {listing}. Nos encantaría saber qué tal fue: unas estrellas y un par de frases ayudan a los próximos huéspedes y a nosotros a mejorar.\n\nPuedes dejar tu opinión durante los 14 días siguientes a la salida.",
            'cta' => 'Dejar una opinión',
        ],

        'review_reminder' => [
            'subject' => '¿Un minuto para opinar sobre {listing}?',
            'badge' => 'Recordatorio',
            'heading' => '¿Tienes un minuto?',
            'body' => "Hola {name}:\n\nTe recordamos que todavía puedes dejar tu opinión sobre tu estancia en {listing}. Se tarda un minuto y ayuda a los próximos huéspedes a elegir.\n\nPuedes dejar tu opinión durante los 14 días siguientes a la salida.",
            'cta' => 'Dejar una opinión',
        ],

        'review_final' => [
            'subject' => 'Último recordatorio: opina sobre tu estancia en {listing}',
            'badge' => 'Último recordatorio',
            'heading' => '¿Qué tal {listing}?',
            'body' => "Hola {name}:\n\nEste es nuestro último recordatorio sobre tu estancia en {listing}. Si tienes un minuto, nos encantaría saber qué tal fue.\n\nNo volveremos a escribirte sobre esto.",
            'cta' => 'Dejar una opinión',
        ],

        'lapsed' => [
            'subject' => 'La reserva {reference} se ha cancelado',
            'badge' => 'Reserva cancelada',
            'heading' => 'Tu reserva se ha cancelado',
            'body' => "Hola {name}:\n\nNo recibimos tu documento dentro del plazo de verificación, así que tu reserva en {listing} se ha cancelado y las fechas han quedado libres.\n\nTe reembolsaremos {amount} en tu tarjeta, que es lo que pagaste menos la tarifa no reembolsable de la política de cancelación y las comisiones de procesamiento de la tarjeta. Puede tardar unos días en aparecer.",
        ],

        'payment_failed' => [
            'subject' => 'Un pago de la reserva {reference} no se ha completado',
            'badge' => 'Problema con el pago',
            'heading' => 'No pudimos cobrar un pago programado',
            'body' => "Hola {name}:\n\nTu banco ha rechazado el pago de {amount} con vencimiento el {due_date} de tu estancia en {listing}. Responde a este correo y lo resolvemos contigo.",
        ],

        'rent_week' => [
            'subject' => 'El alquiler de {amount} vence el {due_date}',
            'badge' => 'Recordatorio de alquiler',
            'heading' => 'Tu alquiler vence pronto',
            'body' => "Hola {name}:\n\nTe recordamos que tu alquiler de {amount} de {listing} vence el {due_date}. Ese día lo cobraremos en la tarjeta o cuenta guardada con tu reserva, así que no tienes que hacer nada.\n\nSi tus datos de pago han cambiado, responde a este correo antes de esa fecha.",
        ],

        'rent_days' => [
            'subject' => 'El alquiler de {amount} vence el {due_date}',
            'badge' => 'Recordatorio de alquiler',
            'heading' => 'Tu alquiler vence en unos días',
            'body' => "Hola {name}:\n\nTu alquiler de {amount} de {listing} vence el {due_date}. Ese día lo cobraremos en la tarjeta o cuenta guardada con tu reserva.\n\nSi tus datos de pago han cambiado, responde a este correo para que el pago no falle.",
        ],

        'rent_overdue' => [
            'subject' => 'El alquiler de la reserva {reference} está vencido',
            'badge' => 'Pago vencido',
            'heading' => 'Tu alquiler sigue sin pagarse',
            'body' => "Hola {name}:\n\nVolvimos a intentar cobrar tu alquiler de {amount}, que vencía el {due_date}, y se ha rechazado de nuevo.\n\nResponde a este correo para resolver el pago. Si el alquiler sigue sin pagarse, tu reserva en {listing} podría cancelarse.",
        ],

        'rent_final' => [
            'subject' => 'Necesitamos saber de ti sobre la reserva {reference}',
            'badge' => 'Último aviso',
            'heading' => 'Necesitamos saber de ti',
            'body' => "Hola {name}:\n\nTu alquiler de {amount}, que vencía el {due_date}, sigue sin pagarse tras un nuevo intento.\n\nResponde a este correo o realiza el pago lo antes posible. De lo contrario, tu reserva en {listing} se cancelará.",
        ],
    ],

];
