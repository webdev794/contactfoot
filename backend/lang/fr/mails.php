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
    // Email check (Q21, decisions.md 2026-12-30): the link that confirms a new account's or a changed address.
    'email_check' => [
        'subject' => 'Confirmez votre adresse e-mail sur Contactfoot',
        'intro' => 'Ouvrez le lien ci-dessous pour confirmer que cette adresse e-mail est celle de votre compte Contactfoot.',
        'button' => 'Confirmer mon adresse e-mail',
        'expires' => 'Le lien fonctionne jusqu\'au :date.',
        'not_you' => 'Si vous n\'avez pas créé de compte Contactfoot ni changé votre adresse e-mail, ignorez cet e-mail : rien ne se passe sans vous.',
    ],
    // Bell emails (decisions.md 2026-12-30): the important bells also sent by email (App\Services\BellEmails, BellMail).
    'bells' => [
        'generic_update' => 'Vous avez une nouvelle notification sur Contactfoot.',
        'generic_message' => 'Vous avez un nouveau message sur Contactfoot.',
        'open' => 'Ouvrir sur Contactfoot',
        'open_message' => 'Lire et répondre sur Contactfoot',
        'message_safety' => 'Pour votre sécurité, le message lui-même n\'est pas dans cet e-mail : lisez-le sur Contactfoot.',
        'why_updates' => 'Vous recevez cet e-mail car « Mises à jour importantes » est activé dans Paramètres › E-mails.',
        'why_messages' => 'Vous recevez cet e-mail car « Nouveaux messages » est activé dans Paramètres › E-mails (au plus un e-mail par conversation toutes les :hours heures).',
        'stop_updates' => 'Arrêter les e-mails sur les mises à jour importantes',
        'stop_messages' => 'Arrêter les e-mails sur les nouveaux messages',
        'settings' => 'Modifier mes choix d\'e-mails',
    ],
    // Email change (decisions.md 2026-12-30): told to the OLD address (App\Services\OldAddressNotice, EmailChangedMail).
    'email_changed' => [
        'subject' => 'L\'adresse e-mail de votre compte Contactfoot a été modifiée',
        'intro' => 'L\'adresse e-mail de votre compte Contactfoot a été remplacée par :address le :date.',
        'if_you' => 'Si c\'est vous qui l\'avez changée, vous n\'avez rien à faire : Contactfoot écrit désormais uniquement à la nouvelle adresse.',
        'not_you' => 'Si ce n\'est pas vous, quelqu\'un d\'autre utilise peut-être votre compte. Contactez tout de suite l\'équipe Contactfoot : une réinitialisation du mot de passe partirait maintenant vers la nouvelle adresse.',
        'contact' => 'Contacter l\'équipe Contactfoot',
        'still_in' => 'Si vous pouvez encore vous connecter : changez votre mot de passe et remettez votre adresse dans les Paramètres.',
        'password' => 'Changer mon mot de passe',
    ],
];
