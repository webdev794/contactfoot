<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => 'Sie erhalten diese E-Mail von Contactfoot, der Fußballplattform mit geprüften Vereinen. Contactfoot verlangt nie Geld für einen Verein oder ein Probetraining.',
    'test' => [
        'subject' => 'Test-E-Mail von Contactfoot',
        'body' => 'Dies ist eine Test-E-Mail von der Seite Administration: Contactfoot kann mit diesen Einstellungen E-Mails senden.',
    ],
    'guardian' => [
        'subject' => ':name bittet Sie, auf Contactfoot Elternteil oder Vormund zu sein',
        'subject_unnamed' => 'Ein junger Spieler bittet Sie, auf Contactfoot Elternteil oder Vormund zu sein',
        'intro' => ':name, ein Spieler unter 18, hat diese E-Mail-Adresse auf Contactfoot als die seines Elternteils oder gesetzlichen Vormunds angegeben.',
        'intro_unnamed' => 'Ein Spieler unter 18 hat diese E-Mail-Adresse auf Contactfoot als die seines Elternteils oder gesetzlichen Vormunds angegeben.',
        'how' => 'Wenn Sie Elternteil oder gesetzlicher Vormund und mindestens 18 Jahre alt sind, öffnen Sie den Link unten und melden Sie sich mit dieser E-Mail-Adresse an oder erstellen Sie damit ein kostenloses Konto. Nehmen Sie die Anfrage dann unter Mein Pass an oder lehnen Sie sie ab.',
        'button' => 'Auf die Anfrage antworten',
        'expires' => 'Der Link gilt bis :date.',
        'not_you' => 'Wenn Sie nicht Elternteil oder Vormund dieses Spielers sind, ignorieren Sie diese E-Mail: Ohne Sie passiert nichts.',
    ],
    // Email check (Q21, decisions.md 2026-12-30): the link that confirms a new account's or a changed address.
    'email_check' => [
        'subject' => 'Bestätigen Sie Ihre E-Mail-Adresse bei Contactfoot',
        'intro' => 'Öffnen Sie den Link unten, um zu bestätigen, dass diese E-Mail-Adresse zu Ihrem Contactfoot-Konto gehört.',
        'button' => 'Meine E-Mail-Adresse bestätigen',
        'expires' => 'Der Link funktioniert bis zum :date.',
        'not_you' => 'Wenn Sie kein Contactfoot-Konto erstellt und Ihre E-Mail-Adresse nicht geändert haben, ignorieren Sie diese E-Mail: Ohne Sie passiert nichts.',
    ],
    // Bell emails (decisions.md 2026-12-30): the important bells also sent by email (App\Services\BellEmails, BellMail).
    'bells' => [
        'generic_update' => 'Sie haben eine neue Benachrichtigung auf Contactfoot.',
        'generic_message' => 'Sie haben eine neue Nachricht auf Contactfoot.',
        'open' => 'Auf Contactfoot öffnen',
        'open_message' => 'Auf Contactfoot lesen und antworten',
        'message_safety' => 'Zu Ihrer Sicherheit steht die Nachricht selbst nicht in dieser E-Mail: Lesen Sie sie auf Contactfoot.',
        'why_updates' => 'Sie erhalten diese E-Mail, weil „Wichtige Neuigkeiten“ unter Einstellungen › E-Mails eingeschaltet ist.',
        'why_messages' => 'Sie erhalten diese E-Mail, weil „Neue Nachrichten“ unter Einstellungen › E-Mails eingeschaltet ist (höchstens eine E-Mail pro Unterhaltung alle :hours Stunden).',
        'stop_updates' => 'Keine E-Mails mehr zu wichtigen Neuigkeiten',
        'stop_messages' => 'Keine E-Mails mehr zu neuen Nachrichten',
        'settings' => 'Meine E-Mail-Auswahl ändern',
    ],
    // Email change (decisions.md 2026-12-30): told to the OLD address (App\Services\OldAddressNotice, EmailChangedMail).
    'email_changed' => [
        'subject' => 'Die E-Mail-Adresse Ihres Contactfoot-Kontos wurde geändert',
        'intro' => 'Die E-Mail-Adresse Ihres Contactfoot-Kontos wurde am :date in :address geändert.',
        'if_you' => 'Wenn Sie das selbst geändert haben, müssen Sie nichts tun: Contactfoot schreibt jetzt nur noch an die neue Adresse.',
        'not_you' => 'Wenn Sie es nicht waren, nutzt vielleicht jemand anderes Ihr Konto. Wenden Sie sich sofort an das Contactfoot-Team: Ein Zurücksetzen des Passworts ginge jetzt an die neue Adresse.',
        'contact' => 'Das Contactfoot-Team kontaktieren',
        'still_in' => 'Wenn Sie sich noch anmelden können: Ändern Sie Ihr Passwort und tragen Sie Ihre Adresse in den Einstellungen wieder ein.',
        'password' => 'Mein Passwort ändern',
    ],
];
