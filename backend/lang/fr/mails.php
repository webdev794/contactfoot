<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => 'Vous recevez cet e-mail de Contactfoot, la plateforme du football avec des clubs vérifiés. Contactfoot ne demande jamais d\'argent pour rejoindre un club ou un essai.',
    'test' => [
        'subject' => 'E-mail de test Contactfoot',
        'body' => 'Ceci est un e-mail de test envoyé depuis la page Administration : Contactfoot peut envoyer des e-mails avec ces réglages.',
    ],
    'guardian' => [
        'subject' => ':name vous demande d\'être son parent ou tuteur sur Contactfoot',
        'subject_unnamed' => 'Un jeune joueur vous demande d\'être son parent ou tuteur sur Contactfoot',
        'intro' => ':name, un joueur de moins de 18 ans, a indiqué cette adresse e-mail comme celle de son parent ou tuteur légal sur Contactfoot.',
        'intro_unnamed' => 'Un joueur de moins de 18 ans a indiqué cette adresse e-mail comme celle de son parent ou tuteur légal sur Contactfoot.',
        'how' => 'Si vous êtes son parent ou tuteur légal et avez 18 ans ou plus, ouvrez le lien ci-dessous et connectez-vous, ou créez un compte gratuit, avec cette adresse e-mail. Acceptez ou refusez ensuite la demande dans Mon passeport.',
        'button' => 'Répondre à la demande',
        'expires' => 'Le lien fonctionne jusqu\'au :date.',
        'not_you' => 'Si vous n\'êtes pas le parent ou tuteur de ce joueur, ignorez cet e-mail : rien ne se passe sans vous.',
    ],
];
