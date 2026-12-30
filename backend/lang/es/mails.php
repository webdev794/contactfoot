<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => 'Recibes este correo de Contactfoot, la plataforma de fútbol con clubes verificados. Contactfoot nunca pide dinero para unirse a un club o a una prueba.',
    'test' => [
        'subject' => 'Correo de prueba de Contactfoot',
        'body' => 'Este es un correo de prueba enviado desde la página de Administración: Contactfoot puede enviar correos con esta configuración.',
    ],
    'guardian' => [
        'subject' => ':name te pide que seas su padre, madre o tutor en Contactfoot',
        'subject_unnamed' => 'Un joven jugador te pide que seas su padre, madre o tutor en Contactfoot',
        'intro' => ':name, un jugador menor de 18 años, indicó esta dirección de correo como la de su padre, madre o tutor legal en Contactfoot.',
        'intro_unnamed' => 'Un jugador menor de 18 años indicó esta dirección de correo como la de su padre, madre o tutor legal en Contactfoot.',
        'how' => 'Si eres su padre, madre o tutor legal y tienes 18 años o más, abre el enlace de abajo e inicia sesión, o crea una cuenta gratuita, con esta dirección de correo. Después acepta o rechaza la solicitud en Mi pasaporte.',
        'button' => 'Responder a la solicitud',
        'expires' => 'El enlace funciona hasta el :date.',
        'not_you' => 'Si no eres el padre, la madre o el tutor de este jugador, ignora este correo: no pasa nada sin ti.',
    ],
    // Email check (Q21, decisions.md 2026-12-30): the link that confirms a new account's or a changed address.
    'email_check' => [
        'subject' => 'Confirma tu dirección de correo en Contactfoot',
        'intro' => 'Abre el enlace de abajo para confirmar que esta dirección de correo es la de tu cuenta de Contactfoot.',
        'button' => 'Confirmar mi dirección de correo',
        'expires' => 'El enlace funciona hasta el :date.',
        'not_you' => 'Si no has creado una cuenta de Contactfoot ni cambiado tu dirección de correo, ignora este correo: no pasa nada sin ti.',
    ],
    // Bell emails (decisions.md 2026-12-30): the important bells also sent by email (App\Services\BellEmails, BellMail).
    'bells' => [
        'generic_update' => 'Tienes una nueva notificación en Contactfoot.',
        'generic_message' => 'Tienes un mensaje nuevo en Contactfoot.',
        'open' => 'Abrir en Contactfoot',
        'open_message' => 'Leer y responder en Contactfoot',
        'message_safety' => 'Por tu seguridad, el mensaje en sí no está en este correo: léelo en Contactfoot.',
        'why_updates' => 'Recibes este correo porque «Novedades importantes» está activado en Ajustes › Correos.',
        'why_messages' => 'Recibes este correo porque «Mensajes nuevos» está activado en Ajustes › Correos (como máximo un correo por conversación cada :hours horas).',
        'stop_updates' => 'Dejar de recibir correos sobre novedades importantes',
        'stop_messages' => 'Dejar de recibir correos sobre mensajes nuevos',
        'settings' => 'Cambiar mis opciones de correo',
    ],
    // Email change (decisions.md 2026-12-30): told to the OLD address (App\Services\OldAddressNotice, EmailChangedMail).
    'email_changed' => [
        'subject' => 'Se cambió la dirección de correo de tu cuenta de Contactfoot',
        'intro' => 'La dirección de correo de tu cuenta de Contactfoot se cambió a :address el :date.',
        'if_you' => 'Si hiciste tú el cambio, no tienes que hacer nada: Contactfoot ahora escribe solo a la nueva dirección.',
        'not_you' => 'Si no fuiste tú, puede que otra persona esté usando tu cuenta. Contacta de inmediato con el equipo de Contactfoot: un restablecimiento de contraseña iría ahora a la nueva dirección.',
        'contact' => 'Contactar con el equipo de Contactfoot',
        'still_in' => 'Si todavía puedes iniciar sesión: cambia tu contraseña y vuelve a poner tu dirección en Ajustes.',
        'password' => 'Cambiar mi contraseña',
    ],
];
