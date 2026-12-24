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
];
